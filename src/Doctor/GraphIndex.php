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

    /** @var array<string, array<string, mixed>>|null placeholder id => `target` of its unresolved entry */
    private ?array $targets = null;

    /** @var array<string, true>|null the names the routes have */
    private ?array $routeNames = null;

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
        /** @var list<array<string, mixed>> `metadata.route_sites` */
        public readonly array $routeSites = [],
        /** The routes came from Laravel's route cache. */
        public readonly bool $routesCached = false,
    ) {
        foreach ($graph->edges() as $edge) {
            $this->out[Node::canonicalId($edge->from)][] = $edge;
            $this->in[Node::canonicalId($edge->to)][] = $edge;
        }
        foreach ($graph->nodes() as $node) {
            $this->byType[$node->type->value][] = $node;
        }
    }

    /** Why the resolver could not link the name of this placeholder, when it said. */
    public function reasonFor(string $id): ?string
    {
        return $this->targetFor($id)['reason'] ?? null;
    }

    /** @return array<string, mixed>|null the `target` of the unresolved entry of this placeholder */
    public function targetFor(string $id): ?array
    {
        if ($this->targets === null) {
            $this->targets = [];
            foreach ($this->unresolved as $entry) {
                if (is_array($entry['target'] ?? null)) {
                    $this->targets[Node::canonicalId((string) ($entry['id'] ?? ''))] = $entry['target'];
                }
            }
        }

        return $this->targets[Node::canonicalId($id)] ?? null;
    }

    /** @return list<string> the names the routes of the map have */
    public function routeNames(): array
    {
        if ($this->routeNames === null) {
            $this->routeNames = [];
            foreach ($this->nodes(NodeType::Route) as $route) {
                $name = $route->meta['name'] ?? null;
                if (is_string($name) && ($route->meta['unresolved'] ?? false) !== true) {
                    $this->routeNames[$name] = true;
                }
            }
        }

        return array_map('strval', array_keys($this->routeNames));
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
