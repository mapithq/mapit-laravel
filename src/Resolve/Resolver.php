<?php

namespace Mapit\Resolve;

use InvalidArgumentException;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Merge;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Support\ProjectFiles;

/**
 * Runs after all extractors and links what they only knew by name (schema section 10,
 * rules 7-8): route names to route nodes, view names to page nodes, class names to the
 * node that defines the class. Edges left without an endpoint are removed. Everything
 * it cannot link is reported, never guessed. The input graph is not changed.
 */
final class Resolver
{
    public function resolve(Graph $graph, ProjectFiles $files): ResolveResult
    {
        $nodes = [];
        foreach ($graph->nodes() as $node) {
            $nodes[Node::canonicalId($node->id)] = $node;
        }

        /** @var array<string, string> $renames canonical old id => new id */
        $renames = [];
        /** @var array<string, true> $unlinked canonical ids whose edges become inferred */
        $unlinked = [];
        /** @var array<string, true> $byName canonical placeholder ids matched by route name */
        $byName = [];
        /** @var array<string, true> $bySuffix canonical placeholder ids matched by the end of a route name */
        $bySuffix = [];
        /** @var array<string, Evidence> $byAlias canonical placeholder ids matched through an app's alias map, and where the map says so */
        $byAlias = [];
        /** @var array<string, list<string>> $splits canonical placeholder id => the routes of one definition its name matches */
        $splits = [];
        /** @var array<string, true> $assets canonical placeholder ids of links to a static file no route answers (ADR 0041) */
        $assets = [];
        $unresolved = [];
        /** @var array<string, RouteMatch> $linked edge id => the routes its URL reaches (ADR 0034) */
        $linked = [];
        /** @var array<string, list<Evidence>> $moved route id => the evidence of the links that reached it */
        $moved = [];
        /** @var array<string, true> $replaced canonical placeholder ids whose edges all went to routes */
        $replaced = [];

        $this->routes($graph, $nodes, $files, $renames, $unlinked, $byName, $bySuffix, $byAlias, $unresolved, $splits, $assets, $linked, $moved, $replaced);
        $this->pages($nodes, $files, $renames, $unlinked, $unresolved);
        $this->classes($nodes, $graph, $renames);
        $this->livewire($nodes, $unresolved);

        $resolved = new Graph;
        foreach ($nodes as $key => $node) {
            if (! isset($renames[$key]) && ! isset($splits[$key]) && ! isset($assets[$key]) && ! isset($replaced[$key])) {
                $resolved->addNode($node);
            }
        }
        // A renamed node hands its evidence to the one it turned out to be.
        foreach ($renames as $old => $new) {
            $target = $resolved->node($new);
            $source = $nodes[$old];
            $resolved->addNode(new Node(
                $new,
                NodeType::fromId($new),
                $target?->label ?? $source->label,
                $target?->file,
                $target?->line,
                $target?->meta ?? $source->meta,
                $target?->confidence ?? $source->confidence,
                $source->evidence,
            ));
        }

        foreach ($moved as $id => $evidence) {
            $target = $resolved->node($id);
            $resolved->addNode(new Node($id, NodeType::Route, $target->label, $target->file, $target->line, $target->meta, $target->confidence, $evidence));
        }

        foreach ($graph->edges() as $edge) {
            $from = Node::canonicalId($edge->from);
            $to = Node::canonicalId($edge->to);
            $match = $linked[$edge->id()] ?? null;
            if (isset($assets[$to]) && $match === null) {
                continue;
            }
            $newFrom = $renames[$from] ?? $edge->from;
            // A name that matches one definition on several domains or prefixes gives an edge to each.
            foreach ($match !== null ? array_keys($match->targets) : ($splits[$to] ?? [$renames[$to] ?? $edge->to]) as $newTo) {
                $missing = $resolved->node($newFrom) === null ? $newFrom : ($resolved->node($newTo) === null ? $newTo : null);
                if ($missing !== null) {
                    $unresolved[] = new UnresolvedReference(UnresolvedReference::DANGLING_EDGE, $edge->id(), $edge->evidence, $missing);

                    continue;
                }

                $confidence = $edge->confidence;
                $meta = $edge->meta;
                $evidence = $edge->evidence;
                if (isset($byName[$from]) || isset($byName[$to])) {
                    // An edge through a ternary or an app helper keeps its confidence: finding the route by name does not settle
                    // which branch runs, or that the name the helper built is the one it uses at run time.
                    $guessed = ($meta['via'] ?? null) === 'ternary' || str_starts_with((string) ($meta['via'] ?? ''), 'helper:');
                    $confidence = $guessed ? $confidence : Confidence::Certain;
                    $meta['resolved_by'] = 'name';
                }
                if (isset($byAlias[$from]) || isset($byAlias[$to])) {
                    $confidence = Confidence::Inferred;
                    $meta['resolved_by'] = 'alias';
                    $evidence = [...$evidence, $byAlias[$from] ?? $byAlias[$to]];
                }
                if (isset($bySuffix[$from]) || isset($bySuffix[$to])) {
                    $confidence = Confidence::Inferred;
                    $meta['resolved_by'] = 'name-suffix';
                }
                if (isset($unlinked[$from]) || ($match === null && isset($unlinked[$to]))) {
                    $confidence = Confidence::Inferred;
                }
                if ($match !== null) {
                    $confidence = $match->inferred ? Confidence::Inferred : $confidence;
                    $meta += array_filter(['via' => $match->targets[$newTo]]);
                }

                $resolved->addEdge(new Edge($newFrom, $newTo, $edge->type, $confidence, $evidence, $meta));
            }
        }

        usort($unresolved, static fn (UnresolvedReference $a, UnresolvedReference $b): int => strcmp($a->kind, $b->kind) ?: strcmp($a->id, $b->id));

        return new ResolveResult($resolved, $unresolved);
    }

    /**
     * `route:?:` placeholders, by route name, handling action, or method and URI.
     * Exactly one match rewrites it; none or several leaves the placeholder in place, except that a
     * name matching up to three routes that are one definition (same file, line and name, read under
     * several domains or prefixes) gives an inferred edge to each. A
     * placeholder that says `suffix` (a name from a script, where the app may build its own
     * prefix) is first looked up in the app's own alias map (see RouteAliases), then may match
     * the one route whose name ends with `.` and that name: both inferred.
     */
    private function routes(Graph $graph, array &$nodes, ProjectFiles $files, array &$renames, array &$unlinked, array &$byName, array &$bySuffix, array &$byAlias, array &$unresolved, array &$splits, array &$assets, array &$linked, array &$moved, array &$replaced): void
    {
        /** @var array<string, bool> $assetOnly canonical placeholder id => every edge to it is a link to a static file */
        $assetOnly = [];
        $names = $actions = [];
        /** @var array<string, list<Edge>> $incoming canonical id => the edges that end there */
        $incoming = [];
        /** @var array<string, bool> $computed canonical placeholder id => every edge to it comes from an app wrapper */
        $computed = [];
        foreach ($graph->edges() as $edge) {
            if ($edge->type === EdgeType::HandledBy) {
                $actions[Node::canonicalId($edge->to)][] = $edge->from;
            }
            $to = Node::canonicalId($edge->to);
            $incoming[$to][] = $edge;
            $assetOnly[$to] = ($assetOnly[$to] ?? true) && ($edge->meta['asset'] ?? false) === true;
            $computed[$to] = ($computed[$to] ?? true) && str_starts_with((string) ($edge->meta['via'] ?? ''), 'helper:');
        }
        foreach ($nodes as $node) {
            if ($node->type !== NodeType::Route || $this->isPlaceholder($node)) {
                continue;
            }
            if (isset($node->meta['name'])) {
                $names[$node->meta['name']][] = $node->id;
            }
        }

        $matcher = new RouteMatcher($nodes);
        $aliases = null;
        foreach ($nodes as $key => $node) {
            if ($node->type !== NodeType::Route || ! $this->isPlaceholder($node)) {
                continue;
            }
            if (($node->meta['suffix'] ?? false) === true && isset($node->meta['name']) && ! isset($names[$node->meta['name']])) {
                $aliases ??= RouteAliases::find($files, array_keys($names));
                $alias = $aliases[$node->meta['name']] ?? null;
                $targets = $alias === null ? [] : ($names[$alias['target']] ?? []);
                if (count($targets) === 1) {
                    $renames[$key] = $targets[0];
                    $byAlias[$key] = new Evidence($alias['file'], $alias['line'], 'RouteAliases', "'{$node->meta['name']}' => '{$alias['target']}'");

                    continue;
                }
            }
            $named = isset($node->meta['name']) ? ($names[$node->meta['name']] ?? []) : [];
            // `PUT` and `PATCH` may be registered apart under one name; the form says which.
            if (count($named) > 1 && isset($node->meta['method'])) {
                $named = array_values(array_filter($named, static fn (string $id): bool => in_array(
                    $node->meta['method'], $nodes[Node::canonicalId($id)]->meta['methods'] ?? [], true,
                )));
            }
            if (isset($node->meta['uri']) && ! isset($node->meta['name']) && ! isset($node->meta['action'])) {
                $this->byUri($node, $key, $incoming[$key] ?? [], $matcher, $nodes, $assetOnly[$key] ?? false, $computed[$key] ?? false, $renames, $unlinked, $unresolved, $assets, $linked, $moved, $replaced);

                continue;
            }
            $matches = match (true) {
                $named !== [] => $named,
                isset($node->meta['action']) => $actions[Node::canonicalId("controller_action:{$node->meta['action']}")] ?? [],
                default => [],
            };

            if (count($matches) === 1) {
                $renames[$key] = $matches[0];
                if ($named !== []) {
                    $byName[$key] = true;
                }

                continue;
            }
            if ($named !== [] && count($named) <= self::MAX_SPLIT && $this->oneDefinition($named, $nodes)) {
                // One route written once, seen on several domains or prefixes: each is a possible target.
                $splits[$key] = $named;
                $byName[$key] = true;
                $unlinked[$key] = true;

                continue;
            }
            if ($matches === [] && ($node->meta['suffix'] ?? false) === true && isset($node->meta['name'])) {
                $ending = array_values(array_filter(array_keys($names), static fn (string $name): bool => str_ends_with($name, '.'.$node->meta['name'])));
                $ids = [];
                foreach ($ending as $name) {
                    array_push($ids, ...$names[$name]);
                }
                $ids = array_values(array_unique($ids));
                if (count($ids) === 1) {
                    $renames[$key] = $ids[0];
                    $bySuffix[$key] = true;

                    continue;
                }
            }

            // A link to a file in public/ that no route answers is not a broken reference: no edge, no entry.
            if (($node->meta['asset'] ?? false) === true && ($assetOnly[$key] ?? false)) {
                $assets[$key] = true;

                continue;
            }

            $nodes[$key] = $this->placeholder($node);
            $unlinked[$key] = true;
            $unresolved[] = new UnresolvedReference(UnresolvedReference::PLACEHOLDER, $node->id, $node->evidence, null, $this->lookedFor($node, ($computed[$key] ?? false) ? 'computed_no_route' : null));
        }
    }

    /**
     * A placeholder that asks for a URI. Each edge is matched on its own, because the URL it was written
     * with may name a host: two links to `/login` can reach different routes. When every edge reaches the
     * same route for certain, the placeholder is renamed to it, as a name match is.
     *
     * @param  list<Edge>  $edges
     */
    private function byUri(Node $node, string $key, array $edges, RouteMatcher $matcher, array &$nodes, bool $assetOnly, bool $computed, array &$renames, array &$unlinked, array &$unresolved, array &$assets, array &$linked, array &$moved, array &$replaced): void
    {
        $method = $node->meta['method'] ?? 'GET';
        $found = $missed = $domains = [];
        foreach ($edges as $edge) {
            $domain = $this->domainOf($edge, $nodes);
            $match = $matcher->match($method, $node->meta['uri'], $domain);
            if ($match->targets === []) {
                $missed[] = $edge;
                $domains[$domain ?? ''] = true;
            } else {
                $found[$edge->id()] = $match;
            }
        }

        $certain = array_filter($found, static fn (RouteMatch $match): bool => ! $match->inferred && array_values($match->targets) === [null]);
        $ids = array_unique(array_merge([], ...array_values(array_map(static fn (RouteMatch $match): array => array_keys($match->targets), $found))));
        if ($missed === [] && count($certain) === count($found) && count($ids) === 1) {
            $renames[$key] = reset($ids);

            return;
        }

        foreach ($edges as $edge) {
            $match = $found[$edge->id()] ?? null;
            if ($match === null) {
                continue;
            }
            $linked[$edge->id()] = $match;
            foreach (array_keys($match->targets) as $id) {
                $moved[$id] = [...$moved[$id] ?? $nodes[Node::canonicalId($id)]->evidence, ...$edge->evidence];
            }
        }

        // A link to a file in public/ that no route answers is not a broken reference: no edge, no entry.
        if (($missed !== [] || $edges === []) && ($node->meta['asset'] ?? false) === true && $assetOnly) {
            $assets[$key] = true;

            return;
        }
        if ($missed === [] && $edges !== []) {
            $replaced[$key] = true;

            return;
        }

        $evidence = $found === [] ? $node->evidence : Merge::evidence(array_merge([], ...array_map(static fn (Edge $edge): array => $edge->evidence, $missed)), []);
        // The host is said only when every link left unresolved asked on the same one.
        $domain = count($domains) === 1 ? (string) array_key_first($domains) : '';
        $asked = new Node($node->id, $node->type, $node->label, null, null, [...$node->meta, ...array_filter(['domain' => $domain])], $node->confidence, $evidence);

        $nodes[$key] = $this->placeholder($asked);
        $unlinked[$key] = true;
        $target = $this->lookedFor($asked, $computed ? 'computed_no_route' : null);
        $unresolved[] = new UnresolvedReference(UnresolvedReference::PLACEHOLDER, $node->id, $evidence, null, $target === null ? null : $target + array_filter(['domain' => $domain]));
    }

    /**
     * The host a link asks on: the one written in its URL, or for a redirect the domain of its own route.
     * A link on a page does not say (the page's routes are not followed yet).
     *
     * @param  array<string, Node>  $nodes
     */
    private function domainOf(Edge $edge, array $nodes): ?string
    {
        // `\` is read as `/`, as a browser reads it and as the parser that found the host did.
        $host = parse_url(str_replace('\\', '/', (string) ($edge->meta['href'] ?? '')), PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return strtolower($host);
        }

        return ($edge->meta['via'] ?? null) === 'redirect' ? ($nodes[Node::canonicalId($edge->from)]->meta['domain'] ?? null) : null;
    }

    /** Routes of one definition a name may match before the edge is left unresolved (ADR 0034). */
    private const MAX_SPLIT = 3;

    /**
     * Whether routes are one definition read more than once: the same file, line and name. They differ only
     * in the domain or prefix a condition or a variable gave their group.
     *
     * @param  list<string>  $ids
     * @param  array<string, Node>  $nodes
     */
    private function oneDefinition(array $ids, array $nodes): bool
    {
        $first = $nodes[Node::canonicalId($ids[0])];
        foreach ($ids as $id) {
            $node = $nodes[Node::canonicalId($id)];
            if ($node->file === null || $node->file !== $first->file || $node->line !== $first->line
                || ($node->meta['name'] ?? null) !== ($first->meta['name'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a placeholder asked for, said plainly: a route name, handling action or URI, and the method when it has one.
     * `$reason` is `computed_no_route` when every reference to the name came from an app wrapper that built it.
     *
     * @return array{by: string, value: string, method?: string}|null
     */
    private function lookedFor(Node $node, ?string $reason = null): ?array
    {
        $by = match (true) {
            isset($node->meta['name']) => ['name', $node->meta['name']],
            isset($node->meta['action']) => ['action', $node->meta['action']],
            isset($node->meta['uri']) => ['uri', $node->meta['uri']],
            default => null,
        };

        return $by === null ? null : array_filter([
            'by' => $by[0], 'value' => (string) $by[1], 'method' => $node->meta['method'] ?? null, 'reason' => $reason,
        ]);
    }

    /** View names: `a/b` is `a.b`; an app view is located in `resources/views`. */
    private function pages(array &$nodes, ProjectFiles $files, array &$renames, array &$unlinked, array &$unresolved): void
    {
        $views = $files->viewNames();

        foreach ($nodes as $key => $node) {
            if ($node->type !== NodeType::Page || str_contains($node->id, '::')) {
                continue;
            }
            $name = str_replace('/', '.', substr($node->id, strlen('page:')));
            $id = "page:{$name}";
            $file = $node->file ?? $views[$name] ?? null;

            $page = new Node(
                $id,
                NodeType::Page,
                $name,
                $file,
                $file === null ? null : ($node->line ?? 1),
                $file === null ? [...$node->meta, 'unresolved' => true] : $node->meta,
                $file === null ? Confidence::Inferred : $node->confidence,
                $node->evidence,
            );

            if ($id !== $node->id) {
                $renames[$key] = $id;
                $nodes[$id] = isset($nodes[$id]) ? $nodes[$id]->mergeWith($page) : $page;
            } else {
                $nodes[$key] = $page;
            }

            if ($file === null) {
                $unlinked[$key] = true;
                $unresolved[] = new UnresolvedReference(UnresolvedReference::MISSING_VIEW, $id, $node->evidence, null, ['by' => 'view', 'value' => $name]);
            }
        }
    }

    /**
     * The Livewire components and methods a page could not name (ADR 0039), one entry per id; the note leaves the page.
     *
     * @param  array<string, Node>  $nodes
     */
    private function livewire(array &$nodes, array &$unresolved): void
    {
        $found = [];
        foreach ($nodes as $key => $node) {
            if (! isset($node->meta['livewire_unresolved'])) {
                continue;
            }
            foreach ($node->meta['livewire_unresolved'] as $entry) {
                $id = $entry['id'] ?? "livewire:{$entry['name']}";
                $found[$id] = ['name' => $entry['name'], 'reason' => $entry['reason'], 'evidence' => [...$found[$id]['evidence'] ?? [], Evidence::fromArray($entry['evidence'])]];
            }
            $meta = array_diff_key($node->meta, ['livewire_unresolved' => true]);
            $nodes[$key] = new Node($node->id, $node->type, $node->label, $node->file, $node->line, $meta, $node->confidence, $node->evidence);
        }
        foreach ($found as $id => $entry) {
            $unresolved[] = new UnresolvedReference(UnresolvedReference::LIVEWIRE, (string) $id, Merge::evidence($entry['evidence'], []), null, ['by' => 'livewire', 'value' => $entry['name'], 'reason' => $entry['reason']]);
        }
    }

    /**
     * A reference that guessed the wrong kind of class (`service:X` while `X` is
     * defined as a model) moves to the defining node, if every edge on it allows that.
     */
    private function classes(array $nodes, Graph $graph, array &$renames): void
    {
        $defined = [];
        foreach ($nodes as $node) {
            if ($node->file !== null && $this->isNamedClass($node->type)) {
                $defined[$this->className($node->id)][] = $node->id;
            }
        }

        foreach ($nodes as $key => $node) {
            if ($node->file !== null || ! $this->isNamedClass($node->type)) {
                continue;
            }
            $matches = $defined[$this->className($node->id)] ?? [];
            if (count($matches) === 1 && $this->edgesAllow($graph, $key, $matches[0])) {
                $renames[$key] = $matches[0];
            }
        }
    }

    private function edgesAllow(Graph $graph, string $old, string $new): bool
    {
        foreach ($graph->edges() as $edge) {
            $from = Node::canonicalId($edge->from) === $old ? $new : $edge->from;
            $to = Node::canonicalId($edge->to) === $old ? $new : $edge->to;
            try {
                $edge->withEndpoints($from, $to);
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        return true;
    }

    private function isNamedClass(NodeType $type): bool
    {
        return $type->isClassKeyed() && $type !== NodeType::ControllerAction;
    }

    private function className(string $id): string
    {
        return strtolower(substr($id, strpos($id, ':') + 1));
    }

    private function isPlaceholder(Node $node): bool
    {
        return str_starts_with($node->id, 'route:?:');
    }

    private function placeholder(Node $node): Node
    {
        return new Node($node->id, $node->type, $node->label, null, null, [...$node->meta, 'unresolved' => true], Confidence::Inferred, $node->evidence);
    }
}
