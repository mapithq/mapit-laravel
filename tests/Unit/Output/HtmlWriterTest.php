<?php

use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\NodeType;
use Mapit\Impact\ImpactRules;
use Mapit\Output\HtmlWriter;
use Mapit\Output\JsonWriter;

function viewerScript(string $html, string $id): array
{
    expect(preg_match('#<script type="application/json" id="'.$id.'">(.*?)</script>#s', $html, $m))->toBe(1);

    return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
}

function hostileJson(): string
{
    $graph = new Graph;
    $graph->addNode(makeNode('page:x', NodeType::Page, 'resources/views/x.blade.php', 1, '</script><b>@@APP@@ <!-- $1 \\1'));

    return (new JsonWriter)->encode($graph);
}

it('embeds the graph and the app root without letting labels break out', function () {
    $json = hostileJson();
    $html = (new HtmlWriter)->render($json, '/home/dev/shop');

    expect(viewerScript($html, 'mapit-graph'))->toBe(json_decode($json, true))
        ->and(viewerScript($html, 'mapit-context'))->toBe(['root' => '/home/dev/shop', 'impact' => ImpactRules::toArray()])
        ->and($html)->not->toContain('</script><b>')
        ->and($json)->not->toContain('/home/dev/shop');
});

it('is self-contained: assets inlined, nothing loaded from elsewhere', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toStartWith('<!DOCTYPE html>')
        ->toContain('The Cytoscape Consortium')
        ->not->toContain('/*@@')
        ->not->toMatch('#<script[^>]+src=#i')
        ->not->toMatch('#<link\b[^>]+href=#i')
        ->not->toMatch('#@import#i');
});

it('offers to view as a role and says the result is approximate', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain('<select id="role">')
        ->toContain('Static and approximate');
});

it('writes the file, creating directories', function () {
    $path = sys_get_temp_dir().'/mapit-'.bin2hex(random_bytes(6)).'/nested/index.html';

    (new HtmlWriter)->write('{}', $path, '/app');

    expect(is_file($path))->toBeTrue();
});

it('badges an Inertia page with its client framework and says a layout is one', function () {
    $html = (new HtmlWriter)->render((new JsonWriter)->encode(new Graph), '/app');

    expect($html)->toContain('function clientBadge')
        ->and($html)->toContain('page:inertia::')
        ->and($html)->toContain('n.meta.kind');
});

it('says in a sentence what could not be connected', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain('function unresolvedText')
        ->and($html)->toContain('has no route with this name')
        ->and($html)->toContain('built at run time')
        ->and($html)->toContain('was not found');
});

it('has a Problems tab that lists metadata.problems', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{"problems":[]}}', '/app');

    expect($html)->toContain('id="tab-problems"', 'id="problems"', 'function renderProblems', 'meta.problems', 'Show on map', 'No problems found.');
});

it('names every edge type in plain words', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    foreach (EdgeType::cases() as $type) {
        expect($html)->toContain("{$type->value}: '");
    }
});

it('keeps raw ids and internal fields out of the main panel', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain('Technical id')
        ->and($html)->toContain('Advanced (internal fields)')
        ->and($html)->toContain('View as (estimate)')
        ->and($html)->toContain('id="role-count"');
});

it('keeps layouts and components apart from pages and does not fan out a shared one', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain('Layouts & components')
        ->and($html)->toContain('const isPart')
        ->and($html)->toContain('isSharedPart(current)')
        ->and($html)->toContain('shared by')
        ->and($html)->toContain('press Trace');
});

it('keeps script buttons off the map until asked and says a Livewire view is embedded', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain('id="scripts" type="checkbox">', 'scripts: false')
        ->toContain("meta.handler === 'script'", "meta.directive === 'livewire'")
        ->toContain("'embeds'", '‹Livewire›');
});

it('hides only script elements that lead nowhere, so a link with a tracking handler stays', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain("e.type === 'navigates_to' || e.type === 'submits_to'")
        ->and($html)->toContain('data.nodes.filter(n => isScriptButton(n.id)).length');
});

it('writes the conditions that may contradict each other as one sentence, not raw JSON', function () {
    $html = (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');

    expect($html)->toContain("condition_conflict: 'Conditions that may contradict each other'")
        ->and($html)->toContain('const conflictText')
        ->and($html)->toContain('metaValue(k, v)');
});

function emptyViewer(): string
{
    return (new HtmlWriter)->render('{"nodes":[],"edges":[],"metadata":{}}', '/app');
}

it('names the operation of a query on the edge, and its role when it is a join or a subquery', function () {
    expect(emptyViewer())->toContain('const queryText')
        ->toContain('e.meta.operation')
        ->toContain("['join', 'subquery'].includes(e.meta.role)");
});

it('draws query builder and raw SQL edges in the table colour, and keeps inferred on top', function () {
    $html = emptyViewer();

    expect($html)->toContain("'edge.query-builder, edge.raw-sql'")
        ->toContain("'edge.raw-sql', style: { 'line-style': 'dotted'")
        ->and(strpos($html, "'edge.inferred'"))->toBeGreaterThan(strpos($html, "'edge.raw-sql'"));
});

it('shows the query meta by name, with readable values', function () {
    expect(emptyViewer())->toContain("operation: 'Operation'", "table_via: 'Table name from'", "role: 'Role in query'")
        ->toContain('class constant', 'joined table', 'raw SQL');
});

it('words an unreadable query as a query, not as a route name, for every reason', function () {
    $html = emptyViewer();

    expect($html)->toContain("u.kind === 'query'")
        ->toContain('takes its table or connection name from a variable')
        ->toContain('takes its table or connection name from a property')
        ->toContain('takes its table or connection name from config() or env()')
        ->toContain('builds its table or connection name in code')
        ->toContain('is raw SQL that Mapit cannot read')
        ->toContain('Mapit cannot tell which table it touches');
});

it('lists the unreadable queries of a node with their lines', function () {
    expect(emptyViewer())->toContain("take('unresolved_queries')")
        ->toContain('with a table Mapit cannot read');
});

it('walks a write to a table before a read, as mapit:impact does', function () {
    expect(emptyViewer())->toContain("(b.edge.type === 'writes') - (a.edge.type === 'writes')");
});

it('draws one line for the query edges of a pair that look alike, and lists what they do on it', function () {
    expect(emptyViewer())->toContain('function graphLines')
        ->toContain('JSON.stringify([e.from, e.to, e.type, e.meta.via, e.confidence])')
        ->toContain("join(', ')");
});
