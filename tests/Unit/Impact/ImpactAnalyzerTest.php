<?php

use Mapit\Graph\Confidence;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\NodeType;
use Mapit\Impact\ImpactAnalyzer;

/**
 * @param  list<string>  $ids
 * @param  list<array{0: string, 1: EdgeType, 2: string, 3?: array<string, mixed>, 4?: Confidence}>  $edges
 */
function impactGraph(array $ids, array $edges): Graph
{
    $graph = new Graph;
    foreach ($ids as $id) {
        $graph->addNode(makeNode($id, NodeType::fromId($id), label: substr($id, strpos($id, ':') + 1)));
    }
    foreach ($edges as $edge) {
        $graph->addEdge(makeEdge($edge[0], $edge[2], $edge[1], $edge[3] ?? [], $edge[4] ?? Confidence::Certain));
    }

    return $graph;
}

function impactOn(Graph $graph, string $id, ?string $method = null, bool $certainOnly = false): array
{
    return (new ImpactAnalyzer)->analyze($graph, [['id' => $id, 'method' => $method]], $certainOnly)->toArray();
}

function checkoutGraph(): Graph
{
    return impactGraph([
        'page:checkout', 'ui_element:checkout:form:POST:orders.store', 'ui_element:checkout:button:POST:orders.cancel',
        'route:POST:/orders', 'route:POST:/orders/cancel', 'route:GET:/api/orders',
        'controller_action:App\C@store', 'controller_action:App\C@cancel', 'controller_action:App\C@api',
        'service:App\OrderService', 'model:App\Order', 'table:orders',
    ], [
        ['page:checkout', EdgeType::Contains, 'ui_element:checkout:form:POST:orders.store'],
        ['page:checkout', EdgeType::Contains, 'ui_element:checkout:button:POST:orders.cancel'],
        ['ui_element:checkout:form:POST:orders.store', EdgeType::SubmitsTo, 'route:POST:/orders'],
        ['ui_element:checkout:button:POST:orders.cancel', EdgeType::SubmitsTo, 'route:POST:/orders/cancel'],
        ['route:POST:/orders', EdgeType::HandledBy, 'controller_action:App\C@store'],
        ['route:POST:/orders/cancel', EdgeType::HandledBy, 'controller_action:App\C@cancel'],
        ['route:GET:/api/orders', EdgeType::HandledBy, 'controller_action:App\C@api'],
        ['controller_action:App\C@store', EdgeType::Calls, 'service:App\OrderService', ['method' => 'create', 'from_method' => 'store']],
        ['controller_action:App\C@cancel', EdgeType::Calls, 'service:App\OrderService', ['method' => 'cancel', 'from_method' => 'cancel']],
        ['service:App\OrderService', EdgeType::Writes, 'model:App\Order', ['method' => 'create', 'from_method' => 'create']],
        ['controller_action:App\C@api', EdgeType::Reads, 'model:App\Order', ['method' => 'all', 'from_method' => 'api']],
        ['model:App\Order', EdgeType::MapsToTable, 'table:orders'],
    ]);
}

it('walks from a table back to the page, with the chain', function () {
    $report = impactOn(checkoutGraph(), 'table:orders');

    expect($report['counts'])->toBe(['pages' => 1, 'elements' => 1, 'routes' => 2])
        ->and($report['pages'][0]['id'])->toBe('page:checkout')
        ->and($report['pages'][0]['elements'][0]['id'])->toBe('ui_element:checkout:form:POST:orders.store')
        ->and(array_column($report['pages'][0]['elements'][0]['chain'], 'node'))->toBe([
            'route:POST:/orders', 'controller_action:App\C@store', 'service:App\OrderService', 'model:App\Order', 'table:orders',
        ])
        ->and($report['pages'][0]['elements'][0]['chain'][0])->toBe([
            'node' => 'route:POST:/orders', 'edge_type' => 'submits_to', 'method' => null, 'confidence' => 'certain', 'evidence' => 'app/A.php:1',
        ]);
});

it('lists routes no page links to', function () {
    $report = impactOn(checkoutGraph(), 'model:App\Order');

    expect(array_column($report['routes'], 'id'))->toBe(['route:GET:/api/orders']);
});

it('only blames callers of the method that does the work', function () {
    $elements = fn (array $report) => array_column($report['pages'][0]['elements'], 'id');

    // Only create() writes the model, so the cancel button is not affected.
    expect($elements(impactOn(checkoutGraph(), 'model:App\Order')))->toBe(['ui_element:checkout:form:POST:orders.store'])
        ->and($elements(impactOn(checkoutGraph(), 'service:App\OrderService', 'cancel')))->toBe(['ui_element:checkout:button:POST:orders.cancel'])
        ->and($elements(impactOn(checkoutGraph(), 'service:App\OrderService')))->toHaveCount(2);
});

it('goes from a listener to whatever dispatches its event, and reports background entry points', function () {
    $graph = impactGraph([
        'route:POST:/orders', 'controller_action:App\C@store', 'event:App\Placed', 'listener:App\Notify', 'model:App\Log',
        'scheduler:schedule', 'job:App\Prune',
    ], [
        ['route:POST:/orders', EdgeType::HandledBy, 'controller_action:App\C@store'],
        ['controller_action:App\C@store', EdgeType::Dispatches, 'event:App\Placed', ['from_method' => 'store']],
        ['listener:App\Notify', EdgeType::Listens, 'event:App\Placed', ['method' => 'handle']],
        ['listener:App\Notify', EdgeType::Writes, 'model:App\Log', ['method' => 'create', 'from_method' => 'handle']],
        ['scheduler:schedule', EdgeType::Schedules, 'job:App\Prune', ['method' => 'handle']],
        ['job:App\Prune', EdgeType::Writes, 'model:App\Log', ['method' => 'delete', 'from_method' => 'handle']],
    ]);
    $report = impactOn($graph, 'model:App\Log');

    expect(array_column($report['routes'], 'id'))->toBe(['route:POST:/orders'])
        ->and(array_column($report['routes'][0]['chain'], 'node'))->toBe(['controller_action:App\C@store', 'event:App\Placed', 'listener:App\Notify', 'model:App\Log'])
        ->and(array_column($report['background'], 'id'))->toBe(['scheduler:schedule']);
});

it('reports pages that include an affected partial or display an affected action', function () {
    $graph = impactGraph([
        'page:partials.price', 'page:cart', 'page:home', 'page:orders.show', 'page:other',
        'ui_element:partials.price:link:GET:orders.show', 'route:GET:/orders', 'controller_action:App\C@show', 'model:App\Order',
    ], [
        ['page:cart', EdgeType::Includes, 'page:partials.price'],
        ['page:home', EdgeType::Includes, 'page:partials.price'],
        ['page:partials.price', EdgeType::Contains, 'ui_element:partials.price:link:GET:orders.show'],
        ['ui_element:partials.price:link:GET:orders.show', EdgeType::NavigatesTo, 'route:GET:/orders'],
        ['route:GET:/orders', EdgeType::HandledBy, 'controller_action:App\C@show'],
        ['controller_action:App\C@show', EdgeType::Renders, 'page:orders.show'],
        ['controller_action:App\C@show', EdgeType::Reads, 'model:App\Order'],
    ]);
    $pages = array_column(impactOn($graph, 'model:App\Order')['pages'], null, 'id');

    expect(array_keys($pages))->toBe(['page:cart', 'page:home', 'page:orders.show', 'page:partials.price'])
        ->and($pages['page:cart']['reason'])->toBe('includes partials.price')
        ->and($pages['page:orders.show']['reason'])->toBe('displays App\C@show')
        ->and($pages['page:partials.price']['elements'])->toHaveCount(1);
});

it('does not follow redirects backwards', function () {
    $graph = impactGraph([
        'route:GET:/', 'route:POST:/save', 'controller_action:App\C@home', 'controller_action:App\C@save', 'model:App\Order',
    ], [
        ['route:GET:/', EdgeType::HandledBy, 'controller_action:App\C@home'],
        ['route:POST:/save', EdgeType::HandledBy, 'controller_action:App\C@save'],
        ['controller_action:App\C@save', EdgeType::NavigatesTo, 'route:GET:/'],
        ['controller_action:App\C@home', EdgeType::Reads, 'model:App\Order'],
    ]);

    expect(array_column(impactOn($graph, 'model:App\Order')['routes'], 'id'))->toBe(['route:GET:/']);
});

it('reaches the pages of a Filament resource that manages the model', function () {
    $graph = impactGraph(['resource:App\PostResource', 'page:livewire::App\ListPosts', 'model:App\Post'], [
        ['resource:App\PostResource', EdgeType::Manages, 'model:App\Post'],
        ['resource:App\PostResource', EdgeType::Registers, 'page:livewire::App\ListPosts'],
    ]);

    expect(array_column(impactOn($graph, 'model:App\Post')['pages'], 'id'))->toBe(['page:livewire::App\ListPosts']);
});

it('drops inferred edges when asked for certain ones only', function () {
    $graph = impactGraph(['route:GET:/', 'controller_action:App\C@home', 'model:App\Order'], [
        ['route:GET:/', EdgeType::HandledBy, 'controller_action:App\C@home'],
        ['controller_action:App\C@home', EdgeType::Reads, 'model:App\Order', [], Confidence::Inferred],
    ]);

    expect(impactOn($graph, 'model:App\Order')['counts']['routes'])->toBe(1)
        ->and(impactOn($graph, 'model:App\Order', certainOnly: true)['counts']['routes'])->toBe(0);
});

it('ends on cycles and gives the same answer twice', function () {
    $graph = impactGraph(['service:App\A', 'service:App\B'], [
        ['service:App\A', EdgeType::Calls, 'service:App\B'],
        ['service:App\B', EdgeType::Calls, 'service:App\A'],
    ]);

    expect(impactOn($graph, 'service:App\A'))->toBe(impactOn($graph, 'service:App\A'));
});

it('shows each table of one method with its own operation and role, a write before a read', function () {
    $job = 'job:App\J';
    $graph = impactGraph([$job, 'table:orders', 'table:notes', 'table:lines'], [
        [$job, EdgeType::Reads, 'table:orders', ['method' => 'get', 'operation' => 'select', 'role' => 'target', 'from_method' => 'handle']],
        [$job, EdgeType::Writes, 'table:orders', ['method' => 'update', 'operation' => 'update', 'role' => 'target', 'from_method' => 'handle']],
        [$job, EdgeType::Reads, 'table:notes', ['method' => 'join', 'operation' => 'select', 'role' => 'join', 'from_method' => 'handle']],
        [$job, EdgeType::Writes, 'table:lines', ['method' => 'insert', 'operation' => 'insert', 'role' => 'target', 'from_method' => 'handle']],
    ]);
    $step = static function (string $table) use ($graph): string {
        $chain = impactOn($graph, $table)['background'][0]['chain'];

        return implode(' ', [$chain[0]['edge_type'], $chain[0]['operation'], $chain[0]['role']]);
    };

    expect($step('table:orders'))->toBe('writes update target')
        ->and($step('table:notes'))->toBe('reads select join')
        ->and($step('table:lines'))->toBe('writes insert target');
});
