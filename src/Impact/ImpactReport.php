<?php

namespace Mapit\Impact;

use Mapit\Doctor\GraphIndex;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;

/**
 * What the walk reached, grouped the way a person checks it: pages and their
 * elements, routes no page links to, and entry points with no screen at all.
 */
final class ImpactReport
{
    private const BACKGROUND = [NodeType::Scheduler, NodeType::Command, NodeType::Event, NodeType::Listener, NodeType::Job];

    /** @var array<string, string> canonical node id => key of the first (shortest) state that reached it */
    private array $first = [];

    /**
     * @param  array<string, array{id: string, method: string|null, parent: string|null, edge: Edge|null, callers: int}>  $states  in the order reached
     * @param  \Closure(Edge): bool  $usable
     */
    public function __construct(
        private readonly GraphIndex $index,
        private readonly array $states,
        private readonly \Closure $usable,
    ) {
        foreach ($states as $key => $state) {
            $this->first[Node::canonicalId($state['id'])] ??= $key;
        }
    }

    /**
     * A chain lists the steps from an affected node down to the target.
     *
     * @return array{target: list<string>, counts: array{pages: int, elements: int, routes: int}, pages: list<array<string, mixed>>, routes: list<array<string, mixed>>, background: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        $targets = [];
        foreach ($this->states as $state) {
            if ($state['parent'] === null) {
                $targets[$state['id']] = true;
            }
        }

        $pages = [];
        $elements = 0;
        $routes = [];
        $routeCount = 0;
        $background = [];
        foreach ($this->first as $key) {
            $node = $this->node($this->states[$key]['id']);
            if ($node->type === NodeType::Page) {
                $pages[$node->id] ??= $this->entry($node) + ['reason' => null, 'elements' => []];
                $pages[$node->id]['reason'] = $this->reason($key);
            } elseif ($node->type === NodeType::UiElement) {
                $elements++;
                foreach ($this->index->incoming($node->id, EdgeType::Contains) as $edge) {
                    if (($this->usable)($edge)) {
                        $page = $this->node($edge->from);
                        $pages[$page->id] ??= $this->entry($page) + ['reason' => null, 'elements' => []];
                        $pages[$page->id]['elements'][] = $this->entry($node) + ['chain' => $this->chain($key)];
                    }
                }
            } elseif ($node->type === NodeType::Route) {
                $routeCount++;
                if (! $this->linkedFromAPage($node->id)) {
                    $routes[] = $this->entry($node) + ['chain' => $this->chain($key)];
                }
            }
        }

        // Pages that display something affected. The walk does not continue from them.
        foreach ($this->states as $key => $state) {
            $id = $state['id'];
            $type = NodeType::fromId($id);
            // A class that mixes methods is looked at once per affected method, any other node once.
            $aware = in_array($type, ImpactRules::METHOD_AWARE, true);
            if (! $aware && $this->first[Node::canonicalId($id)] !== $key) {
                continue;
            }
            $shows = ImpactRules::SHOWS[$type->value] ?? null;
            // A resource reached through one of its own pages says nothing about the others.
            if ($shows === null || $this->states[$key]['edge']?->type === EdgeType::Registers) {
                continue;
            }
            foreach ($this->index->outgoing($id, $shows) as $edge) {
                $from = $edge->meta['from_method'] ?? null;
                $other = $aware && $state['method'] !== null && is_string($from) && strcasecmp($from, $state['method']) !== 0;
                if (! $other && ($this->usable)($edge) && NodeType::fromId($edge->to) === NodeType::Page) {
                    $page = $this->node($edge->to);
                    $pages[$page->id] ??= $this->entry($page) + ['reason' => 'displays '.$this->node($id)->label, 'elements' => []];
                }
            }
        }

        foreach ($this->states as $key => $state) {
            $node = $this->node($state['id']);
            if ($state['callers'] === 0 && in_array($node->type, self::BACKGROUND, true)) {
                $background[$node->id] ??= $this->entry($node) + ['chain' => $this->chain($key)];
            }
        }

        $pages = $this->sorted(array_values($pages));
        foreach ($pages as &$page) {
            $page['elements'] = $this->sorted($page['elements']);
        }
        unset($page);

        $targets = array_keys($targets);
        sort($targets, SORT_STRING);

        return [
            'target' => $targets,
            'counts' => ['pages' => count($pages), 'elements' => $elements, 'routes' => $routeCount],
            'pages' => $pages,
            'routes' => $this->sorted($routes),
            'background' => $this->sorted(array_values($background)),
        ];
    }

    private function node(string $id): Node
    {
        return $this->index->graph->node($id) ?? throw new \LogicException("Edge endpoint '{$id}' is not in the graph.");
    }

    /** @return array{id: string, label: string, file: string|null, line: int|null} */
    private function entry(Node $node): array
    {
        return ['id' => $node->id, 'label' => $node->label, 'file' => $node->file, 'line' => $node->line];
    }

    /** Why a page is listed, when it is not simply because of the elements on it. */
    private function reason(string $key): ?string
    {
        $edge = $this->states[$key]['edge'];
        if ($edge === null) {
            return 'is the target';
        }

        return $edge->type === EdgeType::Includes ? 'includes '.$this->node($edge->to)->label : null;
    }

    private function linkedFromAPage(string $route): bool
    {
        foreach ($this->index->incoming($route, EdgeType::NavigatesTo, EdgeType::SubmitsTo) as $edge) {
            if (($this->usable)($edge) && NodeType::fromId($edge->from) === NodeType::UiElement) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{node: string, label: string, edge_type: string, method: string|null, confidence: string, evidence: string}|array<string, mixed>> */
    private function chain(string $key): array
    {
        $chain = [];
        while (($edge = $this->states[$key]['edge']) !== null && ($parent = $this->states[$key]['parent']) !== null) {
            $method = $edge->meta['method'] ?? null;
            $chain[] = [
                'node' => $this->states[$parent]['id'],
                'edge_type' => $edge->type->value,
                'method' => is_string($method) ? $method : null,
                'confidence' => $edge->confidence->value,
                'evidence' => $edge->evidence[0]->file.':'.$edge->evidence[0]->line,
            ] + array_filter(
                // What a query does to the table, and whether it is a join or a subquery of it (ADR 0038).
                ['operation' => $edge->meta['operation'] ?? null, 'role' => $edge->meta['role'] ?? null],
                is_string(...),
            );
            $key = $parent;
        }

        return $chain;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function sorted(array $entries): array
    {
        usort($entries, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']) ?: strcmp($a['id'], $b['id']));

        return $entries;
    }
}
