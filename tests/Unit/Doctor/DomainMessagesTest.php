<?php

use Mapit\Doctor\Routes;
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

    expect($messages)->toContain('No route for GET /pricing (relative to /{locale}/v2/products on shop.example.test).')
        ->and($messages)->toContain('No route for GET /login (relative to /).');
});
