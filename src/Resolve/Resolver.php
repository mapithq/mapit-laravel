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
use Mapit\Routes\RouteVariants;
use Mapit\Support\ProjectFiles;
use Mapit\Support\RelativeUrl;

/**
 * Runs after all extractors and links what they only knew by name (schema section 10,
 * rules 7-8): route names to route nodes, view names to page nodes, class names to the
 * node that defines the class. Edges left without an endpoint are removed. Everything
 * it cannot link is reported, never guessed. The input graph is not changed.
 */
final class Resolver
{
    /**
     * @param  array<string, mixed>|null  $generating  the `route_sites` entry a missing route name is reported with, when the app generates routes
     * @param  list<array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null}>  $unregistered  route files a runtime scan registered nothing from
     */
    public function resolve(Graph $graph, ProjectFiles $files, ?array $generating = null, array $unregistered = [], array $known = []): ResolveResult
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
        $unresolved = $known;
        /** @var array<string, RouteMatch> $linked edge id => the routes its URL reaches (ADR 0034) */
        $linked = [];
        /** @var array<string, list<Evidence>> $moved route id => the evidence of the links that reached it */
        $moved = [];
        /** @var array<string, true> $replaced canonical placeholder ids whose edges all went to routes */
        $replaced = [];

        $this->routes($graph, $nodes, $files, $renames, $unlinked, $byName, $bySuffix, $byAlias, $unresolved, $splits, $assets, $linked, $moved, $replaced, $generating, $unregistered);
        $this->pages($nodes, $files, $renames, $unlinked, $unresolved);
        $this->classes($nodes, $graph, $renames);
        $this->livewire($nodes, $unresolved);
        $this->queries($nodes, $unresolved);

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

        $documents = new PageBases($graph->nodes(), $graph->edges(), $files);
        foreach ($graph->edges() as $edge) {
            $from = Node::canonicalId($edge->from);
            $to = Node::canonicalId($edge->to);
            $match = $linked[$edge->id()] ?? null;
            // The relative pattern of an anchor already names its route; a `<base href>` takes it away (ADR 0027, amendment).
            if (($edge->meta['anchor'] ?? false) === true && ! str_starts_with($to, 'route:?:')
                && ($page = $documents->pageOf($edge->from)) !== null && $documents->hasBaseTag($page)) {
                continue;
            }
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
                unset($meta['mixed'], $meta['rewritten'], $meta['anchor'], $meta['unfollowed']);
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
                    $meta += array_filter(['via' => $match->targets[$newTo], 'base_route' => $match->bases[$newTo] ?? null]);
                }
                // A route read from the code only (the static fallback) may not exist in the app that runs: a link to it is a guess.
                if (($resolved->node($newTo)?->meta['not_registered_at_runtime'] ?? false) === true) {
                    $confidence = Confidence::Inferred;
                }
                if ($match === null && isset($splits[$to])) {
                    $meta['variants'] = count($splits[$to]); // one of these routes runs: the viewer can draw them as one
                }

                // A click handler may cancel the link: finding its route does not settle that (ADR 0027, amendment).
                if (($edge->meta['unfollowed'] ?? false) === true) {
                    $confidence = Confidence::Inferred;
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
    private function routes(Graph $graph, array &$nodes, ProjectFiles $files, array &$renames, array &$unlinked, array &$byName, array &$bySuffix, array &$byAlias, array &$unresolved, array &$splits, array &$assets, array &$linked, array &$moved, array &$replaced, ?array $generating, array $unregistered): void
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

        // A route read from the code only (the static fallback) must not make a name or an action ambiguous: when a
        // registered route has it too, the registered one is the match.
        $names = $this->preferRegistered($names, $nodes);
        $actions = $this->preferRegistered($actions, $nodes);

        // What the booted router holds, without the routes the static fallback added: a missing name is compared with these.
        $booted = array_keys(array_filter($names, static fn (array $ids): bool => array_filter($ids, static fn (string $id): bool => ($nodes[Node::canonicalId($id)]->meta['not_registered_at_runtime'] ?? false) !== true) !== []));

        $matcher = new RouteMatcher($nodes);
        $pages = new PageBases($nodes, $graph->edges(), $files);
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
                $this->byUri($node, $key, $incoming[$key] ?? [], $matcher, $pages, $nodes, $assetOnly[$key] ?? false, $computed[$key] ?? false, $renames, $unlinked, $unresolved, $assets, $linked, $moved, $replaced);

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
            $target = $this->lookedFor($node, ($computed[$key] ?? false) ? 'computed_no_route' : null);
            if ($this->hasNoRoute($node, $names)) {
                $asked = (string) $node->meta['name'];
                $missed = $this->unregisteredFor($asked, $unregistered);
                $notRegistered = $missed === null ? null : ['route_file' => $missed['file']]
                    + array_filter(['computed' => $computed[$key] ?? false, 'condition' => $missed['condition'], 'site' => $missed['site']]);
                if ($generating !== null) {
                    // Named first. The unregistered file is said beside it, under its own key: `site` is the generating one.
                    $target = [...$target, 'reason' => 'may_be_generated', 'site' => ['file' => $generating['file'], 'line' => $generating['line'], 'kind' => $generating['kind']]]
                        + array_filter(['unregistered' => $notRegistered]);
                } elseif ($notRegistered !== null) {
                    // Only a file strictly closer to the name than any booted route explains it away; else a typo beside one
                    // small unregistered file would no longer be a broken link.
                    $target = $missed['shared'] > $this->closest($asked, $booted)
                        ? [...$target, 'reason' => 'group_not_registered', ...$notRegistered]
                        : [...$target, 'unregistered' => $notRegistered];
                }
            }
            $unresolved[] = new UnresolvedReference(UnresolvedReference::PLACEHOLDER, $node->id, $node->evidence, null, $target);
        }
    }

    /**
     * Whether a placeholder asks for a route name, written out, that no route read has. A name some route has
     * (several, or with another method) is not missing, and neither is a script's name that route names end with.
     *
     * @param  array<string, list<string>>  $names  route name => route ids
     */
    private function hasNoRoute(Node $node, array $names): bool
    {
        $name = $node->meta['name'] ?? null;
        if (! is_string($name) || isset($names[$name]) || UnresolvedReference::isDynamicName($name)) {
            return false;
        }
        if (($node->meta['suffix'] ?? false) !== true) {
            return true;
        }

        return array_filter(array_keys($names), static fn (string|int $other): bool => str_ends_with((string) $other, ".{$name}")) === [];
    }

    /**
     * The route file that was not registered that holds this very name, else the one whose names are closest to it,
     * sharing at least one segment; the first such file when several are as close. `shared` is how many segments; for
     * the very name it is more than any other name can share.
     *
     * @param  list<array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null}>  $unregistered
     * @return array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null, shared: int}|null
     */
    private function unregisteredFor(string $name, array $unregistered): ?array
    {
        foreach ($unregistered as $file) {
            if (in_array($name, $file['names'], true)) {
                return [...$file, 'shared' => PHP_INT_MAX];
            }
        }
        $best = null;
        foreach ($unregistered as $file) {
            $shared = $this->closest($name, $file['names']);
            if ($shared > ($best['shared'] ?? 0)) {
                $best = [...$file, 'shared' => $shared];
            }
        }

        return $best;
    }

    /**
     * The most leading dot-separated segments this name shares with one of the others. Its last segment is never
     * part of that prefix; another name may be the whole of it (`admin.reports` for `admin.reports.daily`).
     *
     * @param  list<string|int>  $others
     */
    private function closest(string $name, array $others): int
    {
        $asked = explode('.', $name);
        array_pop($asked);
        $most = 0;
        foreach ($others as $other) {
            $segments = explode('.', (string) $other);
            $shared = 0;
            while (isset($asked[$shared], $segments[$shared]) && $asked[$shared] === $segments[$shared]) {
                $shared++;
            }
            $most = max($most, $shared);
        }

        return $most;
    }

    /**
     * @param  array<string, list<string>>  $groups  key => route ids
     * @param  array<string, Node>  $nodes
     * @return array<string, list<string>> each list without the routes marked `not_registered_at_runtime`, unless every one is marked
     */
    private function preferRegistered(array $groups, array $nodes): array
    {
        foreach ($groups as $key => $ids) {
            $registered = array_values(array_filter($ids, static fn (string $id): bool => ($nodes[Node::canonicalId($id)]->meta['not_registered_at_runtime'] ?? false) !== true));
            if ($registered !== [] && count($registered) < count($ids)) {
                $groups[$key] = $registered;
            }
        }

        return $groups;
    }

    /**
     * A placeholder that asks for a URI. Each edge is matched on its own, because the URL it was written
     * with may name a host or be relative, and the page it is on has its own routes: two links to
     * `/login` can reach different routes. When every edge reaches the same route for certain, the
     * placeholder is renamed to it, as a name match is.
     *
     * @param  list<Edge>  $edges
     */
    private function byUri(Node $node, string $key, array $edges, RouteMatcher $matcher, PageBases $pages, array &$nodes, bool $assetOnly, bool $computed, array &$renames, array &$unlinked, array &$unresolved, array &$assets, array &$linked, array &$moved, array &$replaced): void
    {
        $method = $node->meta['method'] ?? 'GET';
        $found = $missed = $domains = $bases = $reasons = $paths = [];
        $relative = true;
        foreach ($edges as $edge) {
            [$asks, $via, $reason] = $this->asks($edge, (string) $node->meta['uri'], $pages, $nodes);
            $match = $this->matchAll($matcher, $method, $asks, $via);
            if (($edge->meta['rewritten'] ?? false) === true && $match->targets !== [] && ! $this->everyVersionAgrees((string) $edge->meta['href'], $asks)) {
                $match = new RouteMatch($match->targets, true, bases: $match->bases);
            }
            if ($match->targets === []) {
                $missed[] = $edge;
                $relative = $relative && ($edge->meta['relative'] ?? false) === true;
                $reasons[$reason ?? ''] = true;
                foreach ($asks ?: [['path' => '', 'domain' => null, 'base' => null]] as $ask) {
                    $domains[$ask['domain'] ?? ''] = true;
                    $bases[$ask['base'] ?? ''] = true;
                    $paths[$ask['path']] = true;
                }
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
        // The host, the base and the reason are said only when every link left unresolved agrees on them.
        $only = static fn (array $seen): ?string => count($seen) === 1 && (string) array_key_first($seen) !== '' ? (string) array_key_first($seen) : null;
        $where = array_filter(['domain' => $only($domains), 'base' => $only($bases)]);
        $asked = new Node($node->id, $node->type, $node->label, null, null, [...$node->meta, ...$where], $node->confidence, $evidence);

        $nodes[$key] = $this->placeholder($asked);
        $unlinked[$key] = true;
        $target = $this->lookedFor($asked, $computed ? 'computed_no_route' : $only($reasons));
        if ($target !== null) {
            // The path that was asked, when it is not the one written: a relative link, or a page under a prefix.
            $path = $only($paths);
            // Said as a fact, not guessed from a missing base: several bases, or one base that is not known.
            $real = static fn (array $seen): int => count(array_filter(array_keys($seen), static fn (string|int $key): bool => (string) $key !== ''));
            $several = $real($bases) > 1 && $real($paths) > 1;
            $target += $where + array_filter(['relative' => $missed !== [] && $relative, 'path' => $path !== $target['value'] ? $path : null, 'several_bases' => $several]);
        }
        $unresolved[] = new UnresolvedReference(UnresolvedReference::PLACEHOLDER, $node->id, $evidence, null, $target);
    }

    /**
     * What one link asks for: a path on a host, once for each route that serves its page.
     *
     * A relative href is resolved against each of those routes; with none, against `/`. A root path is
     * asked on each of their domains. A URL that names its host is asked there, whatever the page.
     *
     * @param  array<string, Node>  $nodes
     * @return array{0: list<array{path: string, domain: string|null, route: string|null, base: string|null}>, 1: string|null, 2: string|null}
     *                                                                                                                                         the asks, `meta.via` of a relative link, and why there is nothing to ask
     */
    private function asks(Edge $edge, string $uri, PageBases $pages, array $nodes): array
    {
        $ask = static fn (string $path, ?string $domain, ?string $route = null, ?string $base = null): array => compact('path', 'domain', 'route', 'base');
        $redirect = ($edge->meta['via'] ?? null) === 'redirect';
        $page = $pages->pageOf($edge->from);
        $href = (string) ($edge->meta['href'] ?? '');

        if (($edge->meta['relative'] ?? false) !== true) {
            // `\` is read as `/`, as a browser reads it and as the parser that found the host did.
            $host = parse_url(str_replace('\\', '/', $href), PHP_URL_HOST);
            $domains = match (true) {
                is_string($host) && $host !== '' => [strtolower($host)],
                // Ternary branches that ask on different hosts: which one is unknown, so is the host.
                ($edge->meta['mixed'] ?? false) === true => [null],
                $redirect => [$nodes[Node::canonicalId($edge->from)]->meta['domain'] ?? null],
                $page !== null => $pages->domains($page),
                default => [null],
            };

            return [array_map(static fn (?string $domain): array => $ask($uri, $domain), $domains), null, null];
        }

        // An Inertia visit resolves against the current URL; only an anchor follows `<base href>` (ADR 0027, amendment).
        $visit = $page !== null && str_contains($page, 'inertia::') && ($edge->meta['anchor'] ?? false) !== true;
        if ($page !== null && ! $visit && $pages->hasBaseTag($page)) {
            return [[], null, 'base-tag'];
        }
        $bases = match (true) {
            $redirect => $pages->route($edge->from),
            $page !== null => $pages->of($page),
            default => [],
        };
        if ($bases === []) {
            return [[$ask(RelativeUrl::resolve('/', $href), null, null, '/')], 'assumed-root', null];
        }

        // A route under a prefix that cannot be read gives no base. When another route gives one, the
        // link is still not settled: a null path asks for nothing and leaves the answer `inferred`.
        $asks = [];
        foreach ($bases as $base) {
            if ($base['uri'] !== null) {
                $asks[] = $ask(RelativeUrl::resolve($base['uri'], $href), $base['domain'], $base['route'], $base['uri']);
            }
        }
        if ($asks !== [] && count($asks) < count($bases)) {
            $asks[] = $ask('', null);
        }

        return [$asks, 'relative', null];
    }

    /**
     * Whether every Inertia version sends a relative href that `<Link>` or `<Form>` rewrites where a browser
     * would (ADR 0034, amendment): it starts with `./` and has no `..`, or each base sits at the root.
     *
     * @param  list<array{path: string, domain: string|null, route: string|null, base: string|null}>  $asks
     */
    private function everyVersionAgrees(string $href, array $asks): bool
    {
        $path = (string) preg_split('/[?#]/', $href, 2)[0];
        if (str_starts_with($path, './') && ! in_array('..', explode('/', $path), true)) {
            return true;
        }

        return array_filter($asks, static fn (array $ask): bool => $ask['base'] !== null && strrpos($ask['base'], '/') > 0) === [];
    }

    /**
     * The routes a link reaches over everything it asks for. It is `certain` only when every ask gives
     * the same routes and each is certain on its own; more than three routes is no answer.
     *
     * @param  list<array{path: string, domain: string|null, route: string|null, base: string|null}>  $asks
     */
    private function matchAll(RouteMatcher $matcher, string $method, array $asks, ?string $via): RouteMatch
    {
        $targets = $bases = $answers = [];
        $inferred = $via === 'assumed-root';
        foreach ($asks as $ask) {
            $match = $ask['path'] === '' ? new RouteMatch : $matcher->match($method, $ask['path'], $ask['domain']);
            $ids = array_keys($match->targets);
            sort($ids, SORT_STRING);
            $answers[implode(' ', $ids)] = true;
            $inferred = $inferred || $match->inferred;
            foreach ($match->targets as $id => $by) {
                $targets[$id] ??= $via ?? $by;
                if ($ask['route'] !== null) {
                    $bases[$id] ??= $ask['route'];
                }
            }
        }
        if (count($targets) > RouteMatcher::MAX_TARGETS) {
            return new RouteMatch;
        }

        return new RouteMatch($targets, $inferred || count($answers) > 1, bases: $bases);
    }

    /** Routes of one definition a name may match before the edge is left unresolved (ADR 0034). */
    private const MAX_SPLIT = 3;

    /**
     * Whether routes are one definition read more than once (`RouteVariants`).
     *
     * @param  list<string>  $ids
     * @param  array<string, Node>  $nodes
     */
    private function oneDefinition(array $ids, array $nodes): bool
    {
        return RouteVariants::oneDefinition(array_map(static fn (string $id): Node => $nodes[Node::canonicalId($id)], $ids));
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
     * The queries an actor makes on a table that cannot be read (ADR 0038), one entry per actor
     * and reason; the working list leaves the node, `meta.unresolved_queries` stays.
     *
     * @param  array<string, Node>  $nodes
     */
    private function queries(array &$nodes, array &$unresolved): void
    {
        foreach ($nodes as $key => $node) {
            $sites = $node->meta['unresolved_query_sites'] ?? null;
            if ($sites === null) {
                continue;
            }
            $meta = array_diff_key($node->meta, ['unresolved_query_sites' => true]);
            $nodes[$key] = new Node($node->id, $node->type, $node->label, $node->file, $node->line, $meta, $node->confidence, $node->evidence);
            ksort($sites, SORT_STRING);
            foreach ($sites as $reason => $found) {
                $evidence = Merge::evidence(array_values(array_map(Evidence::fromArray(...), $found)), []);
                $unresolved[] = new UnresolvedReference(UnresolvedReference::QUERY, $node->id, $evidence, null, ['by' => 'table', 'value' => $reason]);
            }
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
