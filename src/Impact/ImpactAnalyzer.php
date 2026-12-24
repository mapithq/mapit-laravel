<?php

namespace Mapit\Impact;

use Mapit\Doctor\GraphIndex;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;

/**
 * Walks the graph backwards from the targets (ADR 0033). Breadth first, so the
 * chain kept for each node is a shortest one. Visited-ness is per (node, method),
 * as in a forward trace (docs/graph-schema.md section 9).
 */
final class ImpactAnalyzer
{
    /**
     * @param  list<array{id: string, method: string|null}>  $targets
     */
    public function analyze(Graph $graph, array $targets, bool $certainOnly = false): ImpactReport
    {
        $index = new GraphIndex($graph);
        $usable = static fn (Edge $e): bool => ! $certainOnly || $e->confidence === Confidence::Certain;

        $states = [];
        $queue = [];
        foreach ($targets as $target) {
            $node = $graph->node($target['id']);
            if ($node === null) {
                continue;
            }
            $key = $this->key($node->id, $target['method']);
            if (! isset($states[$key])) {
                $states[$key] = ['id' => $node->id, 'method' => $target['method'], 'parent' => null, 'edge' => null, 'callers' => 0];
                $queue[] = $key;
            }
        }

        for ($i = 0; $i < count($queue); $i++) {
            $key = $queue[$i];
            foreach ($this->callers($index, $states[$key]['id'], $states[$key]['method'], $usable) as [$edge, $id, $method]) {
                $states[$key]['callers']++;
                $next = $this->key($id, $method);
                if (! isset($states[$next])) {
                    $states[$next] = ['id' => $id, 'method' => $method, 'parent' => $key, 'edge' => $edge, 'callers' => 0];
                    $queue[] = $next;
                }
            }
        }

        return new ImpactReport($index, $states, $usable);
    }

    /**
     * @param  \Closure(Edge): bool  $usable
     * @return iterable<array{Edge, string, string|null}> the edge, the node that depends on `$id`, and its method
     */
    private function callers(GraphIndex $index, string $id, ?string $method, \Closure $usable): iterable
    {
        $type = NodeType::fromId($id);
        $aware = $method !== null && in_array($type, ImpactRules::METHOD_AWARE, true);
        $calls = static function (Edge $e) use ($aware, $method): bool {
            $called = $e->meta['method'] ?? null;

            return ! $aware || ! is_string($called) || strcasecmp($called, (string) $method) === 0;
        };

        $incoming = $index->incoming($id, ...ImpactRules::FOLLOW);
        // One step is kept per caller: a method that reads and writes a table is shown writing it.
        if ($type === NodeType::Table) {
            usort($incoming, static fn (Edge $a, Edge $b): int => ($b->type === EdgeType::Writes) <=> ($a->type === EdgeType::Writes));
        }

        foreach ($incoming as $edge) {
            $redirect = $edge->type === EdgeType::NavigatesTo && NodeType::fromId($edge->from) === ImpactRules::REDIRECT_FROM;
            if ($redirect || ! $usable($edge) || ! $calls($edge)) {
                continue;
            }
            $from = $edge->meta['from_method'] ?? null;
            yield [$edge, $this->declared($index, $edge->from), is_string($from) ? $from : null];
        }

        // Stored listener -> event: a listener runs when its event is dispatched,
        // so what depends on the listener depends on it through the event.
        if ($type === NodeType::Listener) {
            foreach ($index->outgoing($id, EdgeType::Listens) as $edge) {
                if ($usable($edge) && $calls($edge)) {
                    yield [$edge, $this->declared($index, $edge->to), null];
                }
            }
        }
    }

    private function declared(GraphIndex $index, string $id): string
    {
        return $index->graph->node($id)->id ?? $id;
    }

    private function key(string $id, ?string $method): string
    {
        return Node::canonicalId($id)."\0".strtolower($method ?? '');
    }
}
