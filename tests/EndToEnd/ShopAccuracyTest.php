<?php

use Mapit\Scanner;
use Mapit\Tests\Support\AccuracyReport;
use Mapit\Tests\Support\ExpectedGraph;

const E2E_SHOP = __DIR__.'/../Fixtures/apps/shop';

const ACCURACY_DOC = __DIR__.'/../../docs/accuracy.md';

function shopAccuracy(): AccuracyReport
{
    return AccuracyReport::compare(
        ExpectedGraph::fromFile(E2E_SHOP.'/EXPECTED.md'),
        Scanner::staticOnly()->scan(E2E_SHOP)->graph,
    );
}

/** The client half of Inertia, which each Inertia fixture's EXPECTED.md states in full: elements and what they reach. */
function inertiaClientAccuracy(string $fixture, string $client, string $note): string
{
    $root = __DIR__.'/../Fixtures/apps/'.$fixture;
    $report = AccuracyReport::compare(
        ExpectedGraph::fromFile($root.'/EXPECTED.md'),
        Scanner::staticOnly()->scan($root)->graph,
    );

    return $report->section(
        "Accuracy on the `{$fixture}` fixture",
        "The same scan, for the {$client} client of Inertia, compared with\n"
        ."[EXPECTED.md](../tests/Fixtures/apps/{$fixture}/EXPECTED.md). Only the Inertia layer is scored here: the\n"
        ."`page` and `ui_element` nodes and the edges between them and to routes (`contains`, `includes`,\n"
        ."`navigates_to`, `submits_to`, `authorized_by`). Every file was read by the PHP scanner\n"
        ."(`meta.scan = php`); on the\n"
        .$note,
        ['contains', 'includes', 'navigates_to', 'submits_to', 'authorized_by'],
        ['page', 'ui_element'],
    );
}

function inertiaVueAccuracy(): string
{
    return inertiaClientAccuracy('inertia-vue', 'Vue 3 and Vue 2', 'Node parser see [ADR 0026](decisions/0026-inertia-client-parsing.md).');
}

function inertiaSvelteAccuracy(): string
{
    return inertiaClientAccuracy('inertia-svelte', 'Svelte 4 and 5', 'Node parser see [ADR 0026](decisions/0026-inertia-client-parsing.md).');
}

function inertiaReactAccuracy(): string
{
    return inertiaClientAccuracy('inertia-react', 'React', 'Node parser see [ADR 0026](decisions/0026-inertia-client-parsing.md).');
}

/** The links of client components that name a file, are relative or are plain anchors: only what the elements reach. */
function inertiaLinksAccuracy(): string
{
    $root = __DIR__.'/../Fixtures/apps/inertia-links';
    $report = AccuracyReport::compare(
        ExpectedGraph::fromFile($root.'/EXPECTED.md'),
        Scanner::staticOnly()->scan($root)->graph,
    );

    return $report->section(
        'Accuracy on the `inertia-links` fixture',
        "The links of Vue, React and Svelte pages that name a file, are relative or are plain anchors, compared with\n"
        ."[EXPECTED.md](../tests/Fixtures/apps/inertia-links/EXPECTED.md). Only the edges from elements to routes\n"
        .'are scored.',
        ['navigates_to', 'submits_to'],
        [],
    );
}

/** The route and link layer of a scan with several domains and a URL prefix: only what EXPECTED.md states in full. */
function multiDomainAccuracySection(): string
{
    $root = __DIR__.'/../Fixtures/apps/multi-domain';
    $report = AccuracyReport::compare(
        ExpectedGraph::fromFile($root.'/EXPECTED.md'),
        Scanner::staticOnly()->scan($root)->graph,
    );

    return $report->section(
        'Accuracy on the `multi-domain` fixture',
        "The same scan, for an app with routes on several domains and under a URL prefix, compared with\n"
        ."[EXPECTED.md](../tests/Fixtures/apps/multi-domain/EXPECTED.md) (see\n"
        ."[ADR 0034](decisions/0034-domains-and-relative-links.md)). Only the route and link layer is scored: the\n"
        ."`route`, `page` and `ui_element` nodes and the edges `renders`, `includes`, `contains` and `navigates_to`.\n"
        .'A link is scored by the route it reaches, so a link to the wrong domain is a wrong edge.',
        ['renders', 'includes', 'contains', 'navigates_to'],
        ['route', 'page', 'ui_element'],
    );
}

/** The UI layer of an app with legacy components, embedded Livewire components, script buttons and translated labels. */
function uiLegacyAccuracySection(): string
{
    $root = __DIR__.'/../Fixtures/apps/ui-legacy';
    $markdown = file_get_contents($root.'/EXPECTED.md');
    // The legacy component edges are `includes` edges that EXPECTED.md lists in a table of their own; `order-row` is in both.
    [$head, $legacy] = explode('### `legacy_includes`', $markdown, 2);
    $legacy = preg_replace('/^\| `page:orders\.show` \| `page:components\.order-row` \|.*\R/m', '', $legacy, 1, $removed);
    $removed === 1 || throw new RuntimeException('EXPECTED.md of ui-legacy: the order-row row of legacy_includes was not found.');
    $report = AccuracyReport::compare(new ExpectedGraph($head."### `includes`\n".$legacy), Scanner::staticOnly()->scan($root)->graph);

    return $report->section(
        'Accuracy on the `ui-legacy` fixture',
        "The same scan, for an app with legacy `@component` views, embedded Livewire components, script buttons and\n"
        ."translated button labels, compared with\n"
        ."[EXPECTED.md](../tests/Fixtures/apps/ui-legacy/EXPECTED.md) (see\n"
        ."[ADR 0039](decisions/0039-livewire-embeds-and-script-buttons.md)). Only the UI layer is scored: the `page` and\n"
        ."`ui_element` nodes and the edges `includes`, `triggers` and `navigates_to`. The `submits_to` edges, labels, the `directive`\n"
        .'and `via` of each `includes` edge, the confidence of each edge and the unresolved entries are checked in `tests/EndToEnd/UiLegacyAccuracyTest.php`.',
        ['includes', 'triggers', 'navigates_to'],
        ['page', 'ui_element'],
    );
}

/** The queries that bypass models: tables, the edges to them and the calls that reach them. */
function queriesAccuracySection(): string
{
    $root = __DIR__.'/../Fixtures/apps/queries';
    $report = AccuracyReport::compare(
        ExpectedGraph::fromFile($root.'/EXPECTED.md'),
        Scanner::staticOnly()->scan($root)->graph,
    );

    return $report->section(
        'Accuracy on the `queries` fixture',
        "The same scan, for an app that reaches its tables without going through a model (the `DB` facade, an\n"
        ."injected connection, the query builder and raw SQL), compared with\n"
        ."[EXPECTED.md](../tests/Fixtures/apps/queries/EXPECTED.md) (see\n"
        ."[ADR 0038](decisions/0038-db-query-tracking.md)). Only the database layer is scored: the `table` nodes and\n"
        ."the edges `reads`, `writes` and `calls`. The confidence, operation, role and evidence of each edge, the\n"
        ."queries whose table cannot be read and the \"must not be emitted\" list are checked in\n"
        .'`tests/EndToEnd/QueriesAccuracyTest.php`.',
        ['reads', 'writes', 'calls'],
        ['table'],
    );
}

it('reads every expected edge and node from EXPECTED.md', function () {
    $report = shopAccuracy();

    // The totals EXPECTED.md states; a parsing slip would silently inflate the scores.
    expect(array_sum(array_map(fn (array $g): int => count($g['expected']), $report->edges)))->toBe(65)
        ->and(array_sum(array_map(fn (array $g): int => count($g['expected']), $report->nodes)))->toBe(48);
});

it('emits no edge or node the ground truth does not have', function () {
    $report = shopAccuracy();

    foreach ([...$report->edges, ...$report->nodes] as ['expected' => $expected, 'actual' => $actual]) {
        expect(array_values(array_diff($actual, $expected)))->toBe([]);
    }
});

it('keeps docs/accuracy.md current', function () {
    $markdown = shopAccuracy()->toMarkdown().inertiaVueAccuracy().inertiaReactAccuracy().inertiaSvelteAccuracy().inertiaLinksAccuracy().multiDomainAccuracySection().uiLegacyAccuracySection().queriesAccuracySection();
    fwrite(STDOUT, "\n".$markdown);

    if (getenv('MAPIT_UPDATE_ACCURACY')) {
        file_put_contents(ACCURACY_DOC, $markdown);
    }

    $currentMarkdown = is_file(ACCURACY_DOC) ? file_get_contents(ACCURACY_DOC) : '';

    expect(str_replace(["\r\n", "\r"], "\n", $currentMarkdown))->toBe(
        $markdown,
        'Accuracy changed: run MAPIT_UPDATE_ACCURACY=1 vendor/bin/pest tests/EndToEnd and review the diff.',
    );
});
