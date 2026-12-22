<?php

namespace Mapit\Doctor;

use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Support\ProjectFiles;

/** What every check reads: the resolved graph with its edges indexed both ways. */
final class GraphIndex
{
    /** @var array<string, list<Edge>> by canonical node id */
    private array $in = [];

    /** @var array<string, list<Edge>> */
    private array $out = [];

    /** @var array<string, list<Node>> by type */
    private array $byType = [];

    /**
     * @param  list<array<string, mixed>>  $unresolved  `metadata.unresolved`
     * @param  ProjectFiles|null  $files  the scanned app, for the checks that look for what the graph leaves out
     */
    public function __construct(
        public readonly Graph $graph,
        public readonly array $unresolved = [],
        public readonly ?ProjectFiles $files = null,
        /** `runtime` when the routes came from the booted router, `static` when they were read from files; null when not known. */
        public readonly ?string $scanMode = null,
    ) {
        foreach ($graph->edges() as $edge) {
            $this->out[Node::canonicalId($edge->from)][] = $edge;
            $this->in[Node::canonicalId($edge->to)][] = $edge;
        }
        foreach ($graph->nodes() as $node) {
            $this->byType[$node->type->value][] = $node;
        }
    }

    /** @return list<Node> sorted by id */
    public function nodes(NodeType $type): array
    {
        return $this->byType[$type->value] ?? [];
    }

    /** @return list<Edge> */
    public function incoming(string $id, EdgeType ...$types): array
    {
        return $this->filter($this->in[Node::canonicalId($id)] ?? [], $types);
    }

    /** @return list<Edge> */
    public function outgoing(string $id, EdgeType ...$types): array
    {
        return $this->filter($this->out[Node::canonicalId($id)] ?? [], $types);
    }

    /**
     * @param  list<Edge>  $edges
     * @param  array<EdgeType>  $types
     * @return list<Edge>
     */
    private function filter(array $edges, array $types): array
    {
        return $types === [] ? $edges : array_values(array_filter($edges, static fn (Edge $e): bool => in_array($e->type, $types, true)));
    }
}
