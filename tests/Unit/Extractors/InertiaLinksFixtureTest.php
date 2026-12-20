<?php

use Mapit\Doctor\Doctor;
use Mapit\Graph\EdgeType;
use Mapit\Graph\NodeType;
use Mapit\Scanner;
use Mapit\ScanResult;
use Mapit\Support\ProjectFiles;

const INERTIA_LINKS_FIXTURE = __DIR__.'/../../Fixtures/apps/inertia-links';

function scanInertiaLinks(): ScanResult
{
    static $result = null;

    return $result ??= Scanner::staticOnly()->scan(INERTIA_LINKS_FIXTURE);
}

/** @return array<string, array{0: string|null, 1: string|null}> element id => target_kind, file */
function inertiaLinksElements(): array
{
    $elements = [];
    foreach (scanInertiaLinks()->graph->nodes() as $node) {
        if ($node->type === NodeType::UiElement) {
            $elements[$node->id] = [$node->meta['target_kind'] ?? null, $node->meta['file'] ?? null];
        }
    }
    ksort($elements);

    return $elements;
}

it('marks the elements that name a file in public/, and keeps their ids', function () {
    $prefix = 'ui_element:inertia::Orders/Index:';
    $expected = [
        "{$prefix}link:GET:/files/terms.pdf" => ['asset', 'public/files/terms.pdf'],
        "{$prefix}link:GET:/files/price-list.pdf?v=2" => ['asset', null],
        "{$prefix}link:GET:/storage/reports/latest" => ['asset', null],
        "{$prefix}link:DELETE:/uploads/old.zip" => ['asset', null],
        "{$prefix}button:GET:/files/terms.pdf" => ['asset', 'public/files/terms.pdf'],
        "{$prefix}link:GET:/reports/orders.csv" => ['asset', null],
        "{$prefix}link:GET:/orders" => ['literal', null],
        "{$prefix}link:GET:/suppliers" => ['literal', null],
    ];
    ksort($expected);

    expect(inertiaLinksElements())->toBe($expected)
        ->and(scanInertiaLinks()->graph->node("{$prefix}link:GET:/files/price-list.pdf?v=2")?->meta['path'])->toBe('/files/price-list.pdf');
});

it('draws no edge to a static file that no route answers, and lets a route win', function () {
    $prefix = 'ui_element:inertia::Orders/Index:link:GET:';
    $edges = [];
    foreach (scanInertiaLinks()->graph->edges() as $edge) {
        if (str_starts_with($edge->from, 'ui_element:') && $edge->type === EdgeType::NavigatesTo) {
            $edges[$edge->from] = $edge->to;
        }
        expect($edge->type === EdgeType::SubmitsTo && str_starts_with($edge->from, 'ui_element:'))->toBeFalse($edge->from);
    }
    ksort($edges);

    expect($edges)->toBe([
        "{$prefix}/orders" => 'route:GET:/orders',
        "{$prefix}/reports/orders.csv" => 'route:GET:/reports/orders.csv',
        "{$prefix}/suppliers" => 'route:?:/suppliers',
    ]);
});

it('leaves no route, unresolved entry or doctor line for a static file', function () {
    $result = scanInertiaLinks();
    $placeholders = [];
    foreach ($result->graph->nodes() as $node) {
        if (str_starts_with($node->id, 'route:?:')) {
            $placeholders[] = $node->id;
        }
    }
    $problems = (new Doctor)->diagnose($result->graph, $result->metadata['unresolved'], ProjectFiles::for(INERTIA_LINKS_FIXTURE));
    $messages = implode("\n", array_map(fn ($p): string => $p->message, $problems));
    expect($placeholders)->toBe(['route:?:/suppliers'])
        ->and(array_column($result->metadata['unresolved'], 'id'))->toBe(['route:?:/suppliers'])
        ->and($messages)->toContain('/suppliers')
        ->not->toContain('/files/')->not->toContain('/storage/')->not->toContain('/uploads/');
});
