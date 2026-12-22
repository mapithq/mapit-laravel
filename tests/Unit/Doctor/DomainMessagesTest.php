<?php

use Mapit\Doctor\Checks\UnresolvedReferences;
use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Routes;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Scanner;

const DOMAIN_MESSAGES_FIXTURE = __DIR__.'/../../Fixtures/apps/multi-domain';

function domainProblemMessages(string $code): array
{
    static $problems = null;
    $problems ??= Scanner::staticOnly()->scan(DOMAIN_MESSAGES_FIXTURE)->metadata['problems'];

    return array_values(array_map(static fn (array $p): string => $p['message'], array_filter($problems, static fn (array $p): bool => $p['code'] === $code)));
}

function domainRouteNode(array $meta): Node
{
    return makeNode('route:x', NodeType::Route, 'routes/web.php', 3, 'GET /login', $meta);
}

it('describes a route with its domain, so two /login routes differ', function () {
    expect(Routes::describe(domainRouteNode(['methods' => ['GET', 'HEAD'], 'uri' => 'login', 'name' => 'admin.login', 'domain' => 'admin.example.test'])))
        ->toBe('GET admin.example.test/login (admin.login)')
        ->and(Routes::describe(domainRouteNode(['methods' => ['GET'], 'uri' => 'login'])))->toBe('GET /login')
        ->and(Routes::describe(domainRouteNode(['methods' => ['GET'], 'uri' => '/', 'domain' => '{tenant}.example.test'])))->toBe('GET {tenant}.example.test')
        ->and(Routes::describe(domainRouteNode(['methods' => ['GET'], 'uri' => '/reports', 'domain' => 'env(REPORTS_DOMAIN)'])))->toBe('GET env(REPORTS_DOMAIN)/reports');
});

it('names the domain in the orphaned route messages of the multi-domain fixture', function () {
    $messages = domainProblemMessages('orphaned_route');

    expect($messages)->not->toBeEmpty()
        ->and(implode("\n", $messages))->toContain('GET shop.example.test/{locale}/v2/products is not linked', 'GET env(REPORTS_DOMAIN)/login is not linked');
    foreach ($messages as $message) {
        expect($message)->not->toContain('GET //');
    }
});

it('says which domain and base an unresolved relative link was asked from', function () {
    $messages = domainProblemMessages('unresolved');

    expect($messages)->toContain('No route for GET /{locale}/v2/pricing (relative to /{locale}/v2/products on shop.example.test).')
        ->and($messages)->toContain('No route for GET /login (relative to /).');
});

/** @param  array<string, mixed>  $target */
function unresolvedMessage(array $target): string
{
    $entry = ['kind' => 'placeholder', 'id' => 'route:?:/x', 'evidence' => ['resources/views/a.blade.php:2'], 'target' => ['by' => 'uri', 'value' => '/x', 'method' => 'GET', ...$target]];
    $problems = iterator_to_array((new UnresolvedReferences)->run(new GraphIndex(new Graph, [$entry])), false);

    return $problems[0]->message;
}

it('says the domain a link was asked on when it is not relative', function () {
    expect(unresolvedMessage(['domain' => 'admin.example.test']))->toBe('No route for GET /x on admin.example.test.')
        ->and(unresolvedMessage([]))->toBe('No route for GET /x.');
});

it('prints the path that was asked, not the one written', function () {
    expect(unresolvedMessage(['value' => '/pricing', 'path' => '/{locale}/v2/pricing', 'relative' => true, 'base' => '/{locale}/v2/products', 'domain' => 'shop.example.test']))
        ->toBe('No route for GET /{locale}/v2/pricing (relative to /{locale}/v2/products on shop.example.test).');
});

it('says the links have several bases only when the graph says so', function () {
    expect(unresolvedMessage(['relative' => true]))->toBe('No route for GET /x.')
        ->and(unresolvedMessage(['relative' => true, 'several_bases' => true]))->toBe('No route for GET /x (relative link; the links have several bases).')
        ->and(unresolvedMessage(['relative' => true, 'several_bases' => true, 'domain' => 'shop.example.test']))->toBe('No route for GET /x (relative link; the links have several bases) on shop.example.test.')
        ->and(unresolvedMessage(['relative' => true, 'reason' => 'base-tag']))->toBe('No route for GET /x (relative link on a page with <base href>, which Mapit does not follow).');
});
