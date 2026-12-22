<?php

use Mapit\Graph\Confidence;
use Mapit\Graph\Graph;
use Mapit\Scanner;
use Mapit\Tests\Support\AccuracyReport;
use Mapit\Tests\Support\ExpectedGraph;

const E2E_MULTI_DOMAIN = __DIR__.'/../Fixtures/apps/multi-domain';

function multiDomainGraph(): Graph
{
    static $graph = null;

    return $graph ??= Scanner::staticOnly()->scan(E2E_MULTI_DOMAIN)->graph;
}

/** The layers EXPECTED.md states in full: middleware (`protected_by`) and the rest of the graph are left out on purpose. */
const MULTI_DOMAIN_EDGE_TYPES = ['renders', 'includes', 'contains', 'navigates_to'];

const MULTI_DOMAIN_NODE_TYPES = ['route', 'page', 'ui_element'];

function multiDomainAccuracy(): AccuracyReport
{
    return AccuracyReport::compare(ExpectedGraph::fromFile(E2E_MULTI_DOMAIN.'/EXPECTED.md'), multiDomainGraph());
}

/** @return list<array{expected: list<string>, actual: list<string>, inferred: int}> */
function multiDomainGroups(AccuracyReport $report): array
{
    return [
        ...array_values(array_intersect_key($report->edges, array_flip(MULTI_DOMAIN_EDGE_TYPES))),
        ...array_values(array_intersect_key($report->nodes, array_flip(MULTI_DOMAIN_NODE_TYPES))),
    ];
}

/** @return list<array{from: string, to: string, confidence: string, via: ?string}> */
function multiDomainLinks(): array
{
    $links = [];
    foreach (multiDomainGraph()->edges() as $edge) {
        if ($edge->type->value === 'navigates_to') {
            $links[] = ['from' => $edge->from, 'to' => $edge->to, 'confidence' => $edge->confidence->value, 'via' => $edge->meta['via'] ?? null];
        }
    }

    return $links;
}

/** @return list<string> */
function multiDomainTargets(string $from): array
{
    return array_values(array_map(fn (array $l): string => $l['to'], array_filter(multiDomainLinks(), fn (array $l): bool => $l['from'] === $from)));
}

it('reads every expected edge and node from EXPECTED.md', function () {
    $report = multiDomainAccuracy();

    // The totals EXPECTED.md states (46 edges; 46 nodes and the two placeholders); a parsing slip would inflate the scores.
    $edges = array_intersect_key($report->edges, array_flip(MULTI_DOMAIN_EDGE_TYPES));
    $nodes = array_intersect_key($report->nodes, array_flip(MULTI_DOMAIN_NODE_TYPES));
    expect(array_sum(array_map(fn (array $g): int => count($g['expected']), $edges)))->toBe(46)
        ->and(array_sum(array_map(fn (array $g): int => count($g['expected']), $nodes)))->toBe(48);
});

it('emits no edge or node the ground truth does not have', function () {
    $report = multiDomainAccuracy();

    foreach (multiDomainGroups($report) as ['expected' => $expected, 'actual' => $actual]) {
        expect(array_values(array_diff($actual, $expected)))->toBe([]);
    }
});

it('misses no expected edge or node', function () {
    $report = multiDomainAccuracy();

    foreach (multiDomainGroups($report) as ['expected' => $expected, 'actual' => $actual]) {
        expect(array_values(array_diff($expected, $actual)))->toBe([]);
    }
});

it('marks as inferred exactly the links EXPECTED.md marks inferred', function () {
    $inferred = array_filter(multiDomainLinks(), fn (array $l): bool => $l['confidence'] === Confidence::Inferred->value);

    expect(count($inferred))->toBe(13)
        ->and(count(multiDomainLinks()))->toBe(16);
});

it('honours the "must not be emitted" list of EXPECTED.md', function () {
    $ids = array_map(fn ($n) => $n->id, multiDomainGraph()->nodes());
    $links = multiDomainLinks();
    $certainTo = fn (string $from): array => array_column(array_filter($links, fn (array $l): bool => $l['from'] === $from && $l['confidence'] === 'certain'), 'to');

    // 1, 6: the plain and the env domain `/login` are two routes; no route spells a run-time domain or drops its domain.
    expect($ids)->toContain('route:GET:/login', 'route:GET:env(REPORTS_DOMAIN)/login')
        ->and($ids)->not->toContain('route:GET:/reports');
    // 2: `contact-us` on `v2.products` never reaches the decoy at the root.
    expect(multiDomainTargets('ui_element:v2.products:link:GET:/contact-us'))->toBe(['route:GET:shop.example.test/{locale}/v2/contact-us']);
    // 3, 8: `/login` on the admin page and on `v2.products` never reaches a route of another domain, and never `certain` from admin.
    expect($certainTo('ui_element:admin.login:link:GET:/login'))->toBe([])
        ->and(multiDomainTargets('ui_element:admin.login:link:GET:/login'))->not->toContain('route:GET:env(REPORTS_DOMAIN)/login')
        ->and(multiDomainTargets('ui_element:v2.products:link:GET:/login'))->toBe(['route:GET:/login']);
    // 4: the layout's relative `faq` is never `certain`.
    expect($certainTo('ui_element:layouts.app:link:GET:/faq'))->toBe([]);
    // 5, 9: the page no route renders never reaches the tenant route `certain`, nor any real route for `login`.
    expect($certainTo('ui_element:orphan:link:GET:/dashboard'))->toBe([])
        ->and(multiDomainTargets('ui_element:orphan:link:GET:/login'))->toBe(['route:?:/login']);
    // 7: a host that is no route's domain gives no element (the fixture has none; checked on the ids).
    expect(array_filter($ids, fn (string $id): bool => str_contains($id, 'other.test')))->toBe([]);
    // 10: no bare-URI route for an unreadable prefix, and no link reaches one.
    expect($ids)->not->toContain('route:GET:/offers', 'route:GET:/settings');
    foreach ($links as $link) {
        expect($link['to'])->not->toContain('{?}')->not->toContain('{config(');
    }
});
