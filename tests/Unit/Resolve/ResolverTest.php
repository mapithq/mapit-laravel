<?php

use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Resolve\Resolver;
use Mapit\Scanner;
use Mapit\Support\ProjectFiles;

const RESOLVER_SHOP = __DIR__.'/../../Fixtures/apps/shop';

const ACTION = 'controller_action:App\Http\Controllers\A@show';

function resolveGraph(Graph $graph)
{
    return (new Resolver)->resolve($graph, ProjectFiles::for(RESOLVER_SHOP));
}

function graphWithAction(): Graph
{
    return (new Graph)->addNode(makeNode(ACTION, NodeType::ControllerAction));
}

function routeNode(string $id, array $meta)
{
    return makeNode($id, NodeType::Route, 'routes/web.php', 3, meta: [...$meta, 'methods' => ['GET']]);
}

function redirectTo(Graph $graph, string $placeholder, array $meta, Confidence $confidence = Confidence::Inferred): Graph
{
    return $graph
        ->addNode(makeNode($placeholder, NodeType::Route, null, null, meta: [...$meta, 'unresolved' => true], confidence: $confidence, evidence: [ev('app/A.php', 9)]))
        ->addEdge(makeEdge(ACTION, $placeholder, EdgeType::NavigatesTo, confidence: $confidence, evidence: [ev('app/A.php', 9)]));
}

it('links a route name to its route and makes the edge certain', function () {
    $graph = redirectTo(graphWithAction()->addNode(routeNode('route:GET:/home', ['name' => 'home', 'uri' => '/home'])), 'route:?:home', ['name' => 'home']);

    $result = resolveGraph($graph);
    [$edge] = $result->graph->edges();

    expect($edge->to)->toBe('route:GET:/home')
        ->and($edge->confidence)->toBe(Confidence::Certain)
        ->and($edge->meta['resolved_by'])->toBe('name')
        ->and($result->graph->node('route:?:home'))->toBeNull()
        ->and($result->graph->node('route:GET:/home')->evidence)->toHaveCount(2)
        ->and($result->unresolved)->toBe([]);
});

it('links a uri without raising the confidence', function () {
    $graph = redirectTo(graphWithAction()->addNode(routeNode('route:GET:/home', ['uri' => '/home'])), 'route:?:/home', ['uri' => '/home']);

    [$edge] = resolveGraph($graph)->graph->edges();

    expect($edge->to)->toBe('route:GET:/home')->and($edge->confidence)->toBe(Confidence::Inferred);
});

it('keeps and logs a placeholder that matches nothing or several routes', function (array $routes) {
    $graph = graphWithAction();
    foreach ($routes as $line => $id) {
        // Two definitions of one name: their own lines.
        $graph->addNode(makeNode($id, NodeType::Route, 'routes/web.php', 3 + $line, meta: ['name' => 'home', 'methods' => ['GET']]));
    }
    redirectTo($graph, 'route:?:home', ['name' => 'home'], Confidence::Certain);

    $result = resolveGraph($graph);
    [$edge] = $result->graph->edges();

    expect($edge->to)->toBe('route:?:home')
        ->and($edge->confidence)->toBe(Confidence::Inferred)
        ->and($result->graph->node('route:?:home')->confidence)->toBe(Confidence::Inferred)
        ->and($result->unresolved[0]->toArray())->toBe(['kind' => 'placeholder', 'id' => 'route:?:home', 'target' => ['by' => 'name', 'value' => 'home'], 'evidence' => ['app/A.php:9']]);
})->with([
    'none' => [[]],
    'two' => [['route:GET:/a', 'route:GET:/b']],
]);

it('links view names to their files, with slashes read as dots', function () {
    $graph = graphWithAction()
        ->addNode(makeNode('page:products/index', NodeType::Page, null, null))
        ->addEdge(makeEdge(ACTION, 'page:products/index', EdgeType::Renders));

    $result = resolveGraph($graph);

    expect($result->graph->edges()[0]->to)->toBe('page:products.index')
        ->and($result->graph->node('page:products.index')->file)->toBe('resources/views/products/index.blade.php')
        ->and($result->graph->node('page:products/index'))->toBeNull()
        ->and($result->unresolved)->toBe([]);
});

it('flags a view that has no file', function () {
    $graph = graphWithAction()
        ->addNode(makeNode('page:nope', NodeType::Page, null, null))
        ->addEdge(makeEdge(ACTION, 'page:nope', EdgeType::Renders));

    $result = resolveGraph($graph);

    expect($result->graph->node('page:nope')->meta['unresolved'])->toBeTrue()
        ->and($result->graph->edges()[0]->confidence)->toBe(Confidence::Inferred)
        ->and($result->unresolved[0]->kind)->toBe('missing_view');
});

it('moves a class reference to the node that defines the class', function () {
    $graph = (new Graph)
        ->addNode(makeNode('model:App\Models\Order', NodeType::Model, 'app/Models/Order.php', 9))
        ->addNode(makeNode('service:App\Models\Order', NodeType::Service, null, null, evidence: [ev('app/A.php', 4)]));

    $result = resolveGraph($graph);

    expect($result->graph->node('service:App\Models\Order'))->toBeNull()
        ->and($result->graph->node('model:App\Models\Order')->evidence)->toHaveCount(2);
});

it('keeps a class reference when an edge could not move with it', function () {
    // `calls` cannot end in a model.
    $graph = graphWithAction()
        ->addNode(makeNode('model:App\Models\Order', NodeType::Model, 'app/Models/Order.php', 9))
        ->addNode(makeNode('service:App\Models\Order', NodeType::Service, null, null))
        ->addEdge(makeEdge(ACTION, 'service:App\Models\Order', EdgeType::Calls));

    expect(resolveGraph($graph)->graph->edges()[0]->to)->toBe('service:App\Models\Order');
});

it('removes dangling edges and logs them', function () {
    $graph = graphWithAction()->addEdge(makeEdge(ACTION, 'service:App\Services\Gone', EdgeType::Calls, evidence: [ev('app/A.php', 7)]));

    $result = resolveGraph($graph);

    expect($result->graph->edges())->toBe([])
        ->and($result->unresolved[0]->toArray())->toBe([
            'kind' => 'dangling_edge',
            'id' => ACTION.'|calls|service:App\Services\Gone',
            'missing' => 'service:App\Services\Gone',
            'evidence' => ['app/A.php:7'],
        ]);
});

it('matches uri placeholders by method and action placeholders by handler', function () {
    $graph = Scanner::staticOnly()->scan(__DIR__.'/../../Fixtures/apps/shop')->graph;
    $evidence = [new Evidence('resources/views/x.blade.php', 1, 'BladeExtractor', 'x')];
    $targets = [
        'route:?:POST:/shop/orders' => ['uri' => '/shop/orders', 'method' => 'POST'],
        'route:?:action:App\Http\Controllers\CheckoutController@show' => ['action' => 'App\Http\Controllers\CheckoutController@show'],
        'route:?:DELETE:/shop/orders' => ['uri' => '/shop/orders', 'method' => 'DELETE'],
    ];
    foreach ($targets as $id => $meta) {
        $element = 'ui_element:x:link:GET:'.md5($id);
        $graph->addNode(new Node($element, NodeType::UiElement, 'x', null, null, [], Confidence::Certain, $evidence));
        $graph->addNode(new Node($id, NodeType::Route, $id, null, null, $meta, Confidence::Certain, $evidence));
        $graph->addEdge(new Edge($element, $id, EdgeType::NavigatesTo, Confidence::Certain, $evidence));
    }

    $to = array_map(fn (Edge $e) => $e->to, (new Resolver)->resolve($graph, ProjectFiles::for(__DIR__.'/../../Fixtures/apps/shop'))->graph->edges());

    expect($to)->toContain('route:POST:/shop/orders', 'route:GET:/shop/checkout', 'route:?:DELETE:/shop/orders');
});

it('picks between routes sharing a name by the form method', function () {
    $graph = new Graph;
    $evidence = [new Evidence('resources/views/x.blade.php', 1, 'BladeExtractor', 'x')];
    foreach (['PUT', 'PATCH'] as $method) {
        $graph->addNode(makeNode("route:{$method}:/a/{a}", NodeType::Route, 'routes/web.php', 3, meta: ['name' => 'a.update', 'methods' => [$method], 'uri' => '/a/{a}']));
    }
    $graph->addNode(new Node('ui_element:x:button:PUT:a.update', NodeType::UiElement, 'x', null, null, [], Confidence::Certain, $evidence));
    $graph->addNode(new Node('route:?:PUT:a.update', NodeType::Route, 'a.update', null, null, ['name' => 'a.update', 'method' => 'PUT'], Confidence::Certain, $evidence));
    $graph->addEdge(new Edge('ui_element:x:button:PUT:a.update', 'route:?:PUT:a.update', EdgeType::SubmitsTo, Confidence::Certain, $evidence));

    $edge = resolveGraph($graph)->graph->edges()[0];

    expect($edge->to)->toBe('route:PUT:/a/{a}')->and($edge->confidence)->toBe(Confidence::Certain);
});

it('matches a script route name to the one route whose name ends with it, as inferred', function () {
    $graph = graphWithAction()
        ->addNode(routeNode('route:GET:/a', ['name' => 'web.orders.index']))
        ->addNode(makeNode('route:?:orders.index', NodeType::Route, null, null, meta: ['name' => 'orders.index', 'suffix' => true, 'unresolved' => true], evidence: [ev('app/A.php', 9)]))
        ->addEdge(makeEdge(ACTION, 'route:?:orders.index', EdgeType::NavigatesTo, evidence: [ev('app/A.php', 9)]));

    $edge = collect(resolveGraph($graph)->graph->edges())->first(fn ($e) => $e->type === EdgeType::NavigatesTo);

    expect($edge->to)->toBe('route:GET:/a')
        ->and($edge->confidence)->toBe(Confidence::Inferred)
        ->and($edge->meta['resolved_by'])->toBe('name-suffix');
});

it('leaves a script route name alone when two routes end with it', function () {
    $graph = graphWithAction()
        ->addNode(routeNode('route:GET:/a', ['name' => 'web.orders.index']))
        ->addNode(routeNode('route:GET:/b', ['name' => 'api.orders.index']))
        ->addNode(makeNode('route:?:orders.index', NodeType::Route, null, null, meta: ['name' => 'orders.index', 'suffix' => true, 'unresolved' => true], evidence: [ev('app/A.php', 9)]))
        ->addEdge(makeEdge(ACTION, 'route:?:orders.index', EdgeType::NavigatesTo, evidence: [ev('app/A.php', 9)]));

    $edge = collect(resolveGraph($graph)->graph->edges())->first(fn ($e) => $e->type === EdgeType::NavigatesTo);

    expect($edge->to)->toBe('route:?:orders.index');
});

it('says what an unresolved reference looked for', function () {
    $graph = redirectTo(graphWithAction(), 'route:?:PUT:a.update', ['name' => 'a.update', 'method' => 'PUT']);
    $graph = redirectTo($graph, 'route:?:POST:/x/y', ['uri' => '/x/y', 'method' => 'POST']);
    $graph = redirectTo($graph, 'route:?:action:App\\A@b', ['action' => 'App\\A@b']);

    $targets = array_map(fn ($u) => $u->toArray()['target'], resolveGraph($graph)->unresolved);

    expect($targets)->toContain(['by' => 'name', 'value' => 'a.update', 'method' => 'PUT'])
        ->toContain(['by' => 'uri', 'value' => '/x/y', 'method' => 'POST'])
        ->toContain(['by' => 'action', 'value' => 'App\\A@b']);
});

it('says which view is missing', function () {
    $graph = graphWithAction()->addNode(makeNode('page:nope.page', NodeType::Page, null, null, evidence: [ev('app/A.php', 4)]));

    $target = resolveGraph($graph)->unresolved[0]->toArray()['target'];

    expect($target)->toBe(['by' => 'view', 'value' => 'nope.page']);
});

it('does not link a placeholder to a route whose prefix could not be read, even when the text is the same', function () {
    $graph = redirectTo(
        graphWithAction()->addNode(routeNode('route:GET:/{?}/offers', ['uri' => '/{?}/offers', 'uri_unreadable' => true])),
        'route:?:/{?}/offers',
        ['uri' => '/{?}/offers'],
    );

    [$edge] = resolveGraph($graph)->graph->edges();

    expect($edge->to)->toBe('route:?:/{?}/offers');
});

it('still links the same placeholder when the route has a readable URI', function () {
    $graph = redirectTo(
        graphWithAction()->addNode(routeNode('route:GET:/{?}/offers', ['uri' => '/{?}/offers'])),
        'route:?:/{?}/offers',
        ['uri' => '/{?}/offers'],
    );

    [$edge] = resolveGraph($graph)->graph->edges();

    expect($edge->to)->toBe('route:GET:/{?}/offers');
});

// ------------------------------------------------ one route definition, several ids

/** A route defined once (`routes/web.php:3`) that a provider read under `count` prefixes. */
function routesOfOneDefinition(Graph $graph, int $count, string $name = 'faq'): Graph
{
    foreach (range(1, $count) as $i) {
        $graph->addNode(makeNode("route:GET:/p{$i}/faq", NodeType::Route, 'routes/web.php', 3, meta: ['name' => $name, 'uri' => "/p{$i}/faq", 'methods' => ['GET']] + ($count > 1 ? ['variants' => $count, 'variant_of' => 'route:GET:/p1/faq'] : [])));
    }

    return $graph;
}

it('gives a name that matches one definition on several prefixes an inferred edge to each', function () {
    $graph = redirectTo(routesOfOneDefinition(graphWithAction(), 3), 'route:?:faq', ['name' => 'faq'], Confidence::Certain);

    $result = resolveGraph($graph);
    $edges = array_map(fn ($e) => [$e->to, $e->confidence, $e->meta['resolved_by']], $result->graph->edges());
    sort($edges);

    expect($edges)->toBe([
        ['route:GET:/p1/faq', Confidence::Inferred, 'name'],
        ['route:GET:/p2/faq', Confidence::Inferred, 'name'],
        ['route:GET:/p3/faq', Confidence::Inferred, 'name'],
    ])->and($result->graph->node('route:?:faq'))->toBeNull()
        ->and($result->unresolved)->toBe([]);
});

it('leaves a name unresolved when it matches more than three routes, or routes that are not one definition', function () {
    $four = resolveGraph(redirectTo(routesOfOneDefinition(graphWithAction(), 4), 'route:?:faq', ['name' => 'faq']));
    expect($four->unresolved)->toHaveCount(1)->and($four->graph->node('route:?:faq'))->not->toBeNull();

    // Two definitions of one name (another line, or another file) are not the same route read twice.
    foreach ([['routes/web.php', 9], ['routes/other.php', 3]] as [$file, $line]) {
        $graph = routesOfOneDefinition(graphWithAction(), 1)
            ->addNode(makeNode('route:GET:/other/faq', NodeType::Route, $file, $line, meta: ['name' => 'faq', 'uri' => '/other/faq', 'methods' => ['GET']]));
        $result = resolveGraph(redirectTo($graph, 'route:?:faq', ['name' => 'faq']));

        expect($result->unresolved)->toHaveCount(1)
            ->and(collect($result->graph->edges())->pluck('to')->all())->toBe(['route:?:faq']);
    }
});

it('does not split a match by URI, only by name', function () {
    $graph = routesOfOneDefinition(graphWithAction(), 2);
    $result = resolveGraph(redirectTo($graph, 'route:?:/faq', ['uri' => '/faq']));

    expect($result->unresolved)->toHaveCount(1);
});

function assetLink(Graph $graph, string $uri): Graph
{
    $placeholder = "route:?:{$uri}";

    return $graph
        ->addNode(makeNode($placeholder, NodeType::Route, null, null, meta: ['uri' => $uri, 'asset' => true, 'unresolved' => true], confidence: Confidence::Certain, evidence: [ev('resources/views/a.blade.php', 2)]))
        ->addEdge(makeEdge(ACTION, $placeholder, EdgeType::NavigatesTo, ['asset' => true], evidence: [ev('resources/views/a.blade.php', 2)]));
}

it('drops a link to a static file that no route answers, with no unresolved entry', function () {
    $result = resolveGraph(assetLink(graphWithAction(), '/files/a.pdf'));

    expect($result->graph->node('route:?:/files/a.pdf'))->toBeNull()
        ->and($result->graph->edges())->toBe([])
        ->and($result->unresolved)->toBe([]);
});

it('keeps the edge of a static-file link when a route has the URI', function () {
    $graph = assetLink(graphWithAction()->addNode(routeNode('route:GET:/sitemap.xml', ['uri' => '/sitemap.xml'])), '/sitemap.xml');

    $result = resolveGraph($graph);
    [$edge] = $result->graph->edges();

    expect($edge->to)->toBe('route:GET:/sitemap.xml')
        ->and($edge->meta['asset'])->toBeTrue()
        ->and($result->graph->node('route:?:/sitemap.xml'))->toBeNull()
        ->and($result->unresolved)->toBe([]);
});

it('does not match a literal path to a route with a parameter, asset or not', function () {
    $graph = assetLink(graphWithAction()->addNode(routeNode('route:GET:/orders/{order}/invoice.pdf', ['uri' => '/orders/{order}/invoice.pdf'])), '/orders/1/invoice.pdf');

    $result = resolveGraph($graph);

    // Known issue U3 stays: no edge to the parameter route. A static file is not reported either.
    expect($result->graph->edges())->toBe([])->and($result->unresolved)->toBe([]);

    $link = redirectTo(graphWithAction(), 'route:?:/orders/1/invoice', ['uri' => '/orders/1/invoice']);
    expect(resolveGraph($link)->unresolved)->toHaveCount(1);
});

it('keeps a placeholder that another reference points at', function () {
    $graph = assetLink(graphWithAction(), '/files/a.pdf')
        ->addNode(makeNode('controller_action:App\Http\Controllers\B@show', NodeType::ControllerAction))
        ->addEdge(makeEdge('controller_action:App\Http\Controllers\B@show', 'route:?:/files/a.pdf', EdgeType::NavigatesTo, evidence: [ev('app/B.php', 12)]));

    $result = resolveGraph($graph);

    expect($result->unresolved)->toHaveCount(1)
        ->and($result->graph->node('route:?:/files/a.pdf'))->not->toBeNull();
});
