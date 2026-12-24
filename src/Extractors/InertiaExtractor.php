<?php

namespace Mapit\Extractors;

use Mapit\Controllers\ClassKinds;
use Mapit\Detect\Stack;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Inertia\AliasMap;
use Mapit\Inertia\ComponentFiles;
use Mapit\Inertia\PageResolver;
use Mapit\Inertia\RoutePattern;
use Mapit\Inertia\Scan\ClientElement;
use Mapit\Inertia\Scan\ClientFile;
use Mapit\Inertia\Scan\ReactReader;
use Mapit\Inertia\Scan\ScriptCall;
use Mapit\Inertia\Scan\SvelteReader;
use Mapit\Inertia\Scan\VueReader;
use Mapit\Inertia\SharedProps;
use Mapit\Resolve\PageBases;
use Mapit\Resolve\RouteMatcher;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use Mapit\Support\RelativeUrl;
use Mapit\Support\SourceLines;
use Mapit\Support\StaticFiles;

/**
 * The Inertia layer (ADR 0025). The server side is read where it already is: `Route::inertia()`
 * (RouteExtractor) and `Inertia::render()` / `inertia()` (ControllerExtractor) emit the
 * `page:inertia::<Name>` nodes and their `renders` edges. This extractor runs after them and
 * gives each page its component file, its client and the props its callers pass, and puts the
 * props `HandleInertiaRequests::share()` adds on every page on the middleware that shares them.
 *
 * Nodes: `page` (defined at its component file), `middleware`. No edges.
 * Runs only when `inertiajs/inertia-laravel` is in `composer.json`.
 */
final class InertiaExtractor implements Extractor
{
    private const NAME = 'InertiaExtractor';

    private const PREFIX = 'page:inertia::';

    /** Components and layouts read per scan: a guard against an app that imports everything from everything. */
    private const MAX_COMPONENTS = 400;

    /** Kept from `supports()`, which every scan calls first, for the client of each page. */
    private ?Stack $stack = null;

    public function supports(Stack $stack): bool
    {
        $this->stack = $stack;

        return $stack->hasInertiaServer;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $this->pages($files, $graph);
        $shared = $this->sharedProps($files, $graph);
        $this->clients($files, $graph, $shared);
    }

    /**
     * The links, forms and buttons of every page and of the components and layouts it pulls in,
     * and the `includes` edges between them (ADR 0027). A component's elements belong to the
     * component, once; a page reaches them through `includes`.
     *
     * @param  array<string, array{ability: string, model: string}>  $abilities  `share()` keys that hold `can('x', Model::class)`
     */
    private function clients(ProjectFiles $files, Graph $graph, array $abilities): void
    {
        $locator = new ClassLocator($files);
        $kinds = new ClassKinds($locator, $files);
        $routes = new RouteMatcher($graph->nodes());
        $components = new ComponentFiles($files, AliasMap::for($files));

        /** @var array<string, array{id: string, name: string, kind: string|null, node: Node|null}> $owners by file */
        $owners = [];
        /** @var list<string> $queue */
        $queue = [];
        foreach ($graph->nodes() as $page) {
            if ($page->type === NodeType::Page && str_starts_with($page->id, self::PREFIX) && $page->file !== null && $this->analyze($files, $page->file) !== null) {
                $owners[$page->file] = ['id' => $page->id, 'name' => substr($page->id, strlen(self::PREFIX)), 'kind' => null, 'node' => $page];
                $queue[] = $page->file;
            }
        }

        // Which files each one pulls in, found breadth first from the pages.
        /** @var list<array{from: string, to: string, via: string, lines: list<int>}> $includes */
        $includes = [];
        while ($queue !== [] && count($owners) < self::MAX_COMPONENTS) {
            $file = array_shift($queue);
            foreach ($this->includes($components, $file, $this->analyze($files, $file)) as $include) {
                $includes[] = ['from' => $file, ...$include];
                $target = $include['to'];
                if (! isset($owners[$target])) {
                    if ($this->analyze($files, $target) === null) {
                        continue;
                    }
                    $owners[$target] = ['id' => self::PREFIX.$components->name($target), 'name' => $components->name($target), 'kind' => 'component', 'node' => null];
                    $queue[] = $target;
                }
                if ($include['via'] === 'layout' && $owners[$target]['kind'] !== null) {
                    $owners[$target]['kind'] = 'layout';
                }
            }
        }

        foreach ($includes as $include) {
            if (! isset($owners[$include['to']])) {
                continue;
            }
            $lines = array_values(array_unique($include['lines']));
            sort($lines);
            $graph->addEdge(new Edge(
                $owners[$include['from']]['id'], $owners[$include['to']]['id'], EdgeType::Includes, Confidence::Certain,
                array_map(fn (int $line): Evidence => $this->evidence($files, $include['from'], $line), $lines),
                ['via' => $include['via']],
            ));
        }

        // Every include is known by now, so a link can be asked on the domains of its page.
        $bases = new PageBases($graph->nodes(), $graph->edges());

        foreach ($owners as $file => $owner) {
            $analysis = $this->analyze($files, $file);
            $node = $owner['node'];
            $meta = ['scan' => 'php'];
            if ($node === null) {
                $node = new Node(
                    $owner['id'], NodeType::Page, $owner['name'], $file, 1,
                    ['component' => $owner['name'], 'kind' => $owner['kind'], 'client' => $this->client($file), 'scan' => 'php'],
                    Confidence::Certain, [$this->evidence($files, $file, 1)],
                );
                $graph->addNode($node);
            } else {
                $graph->addNode(new Node($node->id, NodeType::Page, $owner['name'], $file, $node->line, [...$node->meta, ...$meta], Confidence::Certain, $node->evidence));
            }

            $seen = [];
            // Anchors are numbered after the other elements of the file, so reading them changes no id.
            $elements = [...array_filter($analysis->elements, static fn (ClientElement $e): bool => $e->anchor === null),
                ...array_filter($analysis->elements, static fn (ClientElement $e): bool => $e->anchor !== null)];
            foreach ($elements as $element) {
                $key = "{$element->kind}:{$element->method}:{$element->target}";
                $seen[$key] = ($seen[$key] ?? 0) + 1;
                $id = "ui_element:inertia::{$owner['name']}:{$key}".($seen[$key] > 1 ? "~{$seen[$key]}" : '');
                $this->element($files, $graph, $node, $owner['name'], $id, $element, $routes, $bases, $abilities, $locator, $kinds);
            }
        }
    }

    /** @var array<string, ClientFile|null> */
    private array $analyses = [];

    /** The elements and imports of a client file, read once; null for a file of no client we read. */
    private function analyze(ProjectFiles $files, string $file): ?ClientFile
    {
        if (array_key_exists($file, $this->analyses)) {
            return $this->analyses[$file];
        }
        $source = $files->read($file);

        return $this->analyses[$file] = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'vue' => VueReader::analyze($source),
            'jsx', 'tsx' => ReactReader::analyze($source),
            'svelte' => SvelteReader::analyze($source),
            default => null,
        };
    }

    /**
     * The component files a file uses as a tag, and the layout it names, each with the lines
     * that show it: the import and the first use.
     *
     * @return list<array{to: string, via: string, lines: list<int>}>
     */
    private function includes(ComponentFiles $components, string $file, ClientFile $analysis): array
    {
        $byTag = [];
        foreach ($analysis->imports as $local => $import) {
            $byTag[strtolower(str_replace('-', '', $local))] = [$local, $import];
        }

        $found = [];
        foreach ($analysis->tags as $tag) {
            $key = strtolower(str_replace('-', '', $tag['name']));
            if (! isset($byTag[$key])) {
                continue;
            }
            $target = $components->resolve($byTag[$key][1]['spec'], $file);
            if ($target !== null && $target !== $file) {
                $found[$target] ??= ['to' => $target, 'via' => 'component', 'lines' => [$byTag[$key][1]['line'], $tag['line']]];
            }
        }
        foreach ($analysis->layouts as $layout) {
            $spec = $layout['spec'] ?? (isset($analysis->imports[$layout['local']]) ? $analysis->imports[$layout['local']]['spec'] : null);
            $target = $spec === null ? null : $components->resolve($spec, $file);
            if ($target !== null && $target !== $file) {
                $import = $layout['local'] === null ? null : ($analysis->imports[$layout['local']]['line'] ?? null);
                $found[$target] = ['to' => $target, 'via' => 'layout', 'lines' => array_values(array_filter([$import, $layout['line']]))];
            }
        }

        return array_values($found);
    }

    /**
     * @param  array<string, array{ability: string, model: string}>  $abilities
     */
    private function element(ProjectFiles $files, Graph $graph, Node $page, string $component, string $id, ClientElement $element, RouteMatcher $routes, PageBases $bases, array $abilities, ClassLocator $locator, ClassKinds $kinds): void
    {
        $file = (string) $page->file;
        $visible = implode(' && ', array_column($element->conditions, 'expr'));
        $lines = array_values(array_unique([$element->line, ...$element->lines]));
        sort($lines);
        $evidence = array_map(fn (int $line): Evidence => $this->evidence($files, $file, $line), $lines);
        // A literal with no leading `/` is read from the page's own address; the resolver does that (ADR 0034).
        $relative = $element->targetKind === ScriptCall::LITERAL && $this->isRelative($element->target);
        $target = $relative ? '/'.trim(preg_split('/[?#]/', $element->target, 2)[0], '/') : $this->path($element->target);
        // A file in public/ (ADR 0041). `//host/a.js` is another site's address, not a path of this app.
        $static = StaticFiles::of($files);
        $asset = $element->targetKind === ScriptCall::LITERAL && $target !== null
            && ! str_starts_with($target, '//') && $static->isAsset($target);

        $graph->addNode(new Node(
            $id, NodeType::UiElement, $element->label, $file, $element->line,
            array_filter([
                'page' => $component, 'client' => $page->meta['client'] ?? null, 'kind' => $element->kind, 'method' => $element->method,
                'target' => $element->target, 'target_kind' => $asset ? 'asset' : $element->targetKind, 'visible_if' => $visible,
                'path' => $asset ? $target : null, 'file' => $asset ? $static->file($target) : null,
                'method_guessed' => $element->methodGuessed ? true : null,
                'handler' => $element->unfollowed ? 'script' : null,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            Confidence::Certain, $evidence,
        ));
        $graph->addEdge(new Edge($page->id, $id, EdgeType::Contains, Confidence::Certain, [$evidence[0]]));

        $type = $element->kind === 'form' || $element->method !== 'GET' ? EdgeType::SubmitsTo : EdgeType::NavigatesTo;
        $meta = $element->only === [] ? [] : ['only' => $element->only];
        // Only for the resolver, which removes them: the edge stays `inferred` however its route is found.
        $marks = $element->unfollowed ? ['unfollowed' => true] : [];
        if ($element->targetKind === ScriptCall::LITERAL && $target !== null) {
            $route = $element->method === 'GET' ? "route:?:{$target}" : "route:?:{$element->method}:{$target}";
            // `asset`: the resolver drops the edge and this placeholder when no route has the URI.
            $graph->addNode(new Node(
                $route, NodeType::Route, $target, null, null,
                array_filter(['uri' => $target, 'method' => $element->method === 'GET' ? null : $element->method, 'asset' => $asset]),
                Confidence::Certain, $evidence,
            ));
            $graph->addEdge(new Edge($id, $route, $type, Confidence::Certain, $evidence, [
                ...$meta, ...($asset ? ['asset' => true] : []),
                ...($relative ? ['href' => $element->target, 'relative' => true] : []),
                // Only for the resolver, which removes them (ADR 0034 and 0027, amendments).
                ...($relative && $element->rewritten ? ['rewritten' => true] : []),
                ...($relative && $element->anchor === 'href' ? ['anchor' => true] : []), ...$marks,
            ]));
        } elseif (in_array($element->targetKind, [ScriptCall::ROUTE, ScriptCall::ACTION], true)) {
            // By name or by action: the resolver finds the route, as it does for Blade's route() and action().
            $value = substr($element->target, strpos($element->target, ':') + 1);
            [$route, $routeMeta] = $element->targetKind === ScriptCall::ACTION
                ? ["route:?:action:{$value}", ['action' => $value]]
                : (in_array($element->method, ['GET', 'POST'], true)
                    ? ["route:?:{$value}", ['name' => $value, 'suffix' => true]]
                    : ["route:?:{$element->method}:{$value}", ['name' => $value, 'method' => $element->method, 'suffix' => true]]);
            $graph->addNode(new Node($route, NodeType::Route, $value, null, null, $routeMeta, Confidence::Certain, $evidence));
            $graph->addEdge(new Edge($id, $route, $type, Confidence::Certain, $evidence, [...$meta, ...$marks]));
        } elseif ($element->targetKind === ScriptCall::PATTERN && $target !== null) {
            $ids = $routes->matching($element->method, static fn (string $uri): bool => RoutePattern::matches($target, $uri));
            $targets = [];
            foreach ($bases->domains($page->id) as $domain) {
                $targets += $routes->choose($ids, $domain)->targets;
            }
            if (count($targets) === 1) {
                $graph->addEdge(new Edge($id, array_key_first($targets), $type, Confidence::Inferred, $evidence, [...$meta, 'via' => 'url-pattern']));
            }
        } elseif ($element->targetKind === ScriptCall::PATTERN && $this->isRelative($element->target) && ! str_starts_with($element->target, '{}')) {
            // A pattern that starts with a hole is skipped: the hole may be a whole URL.
            $targets = $this->relativeMatches($page->id, $element->method, $element->target, $routes, $bases);
            if (count($targets) === 1) {
                $base = reset($targets);
                $graph->addEdge(new Edge($id, (string) array_key_first($targets), $type, Confidence::Inferred, $evidence, [
                    ...$meta, 'href' => $element->target, 'relative' => true,
                    ...($base === null ? ['via' => 'assumed-root'] : ['via' => 'url-pattern', 'base_route' => $base]),
                    // Only for the resolver: a `<base href>` takes this edge away from an anchor.
                    ...($element->anchor === 'href' ? ['anchor' => true] : []),
                ]));
            }
        }

        // A condition reads `auth.can.update` as `$page.props.auth.can.update`, `props.auth.can.update`
        // or plain `auth.can.update`: the shared key, not preceded by another name.
        foreach ($element->conditions as $condition) {
            foreach ($abilities as $path => $can) {
                if (preg_match('/(?<![\w$])'.preg_quote($path, '/').'(?![\w$])/', $condition['expr']) === 1) {
                    $this->authorizedBy($files, $graph, $id, $file, $condition['line'], $can, $locator, $kinds);
                }
            }
        }
    }

    /**
     * The routes a relative pattern fits, resolved against each route that serves the page; with none, against `/`.
     *
     * @return array<string, string|null> route id => the route it was resolved against
     */
    private function relativeMatches(string $page, string $method, string $pattern, RouteMatcher $routes, PageBases $bases): array
    {
        $found = [];
        foreach ($bases->of($page) ?: [['route' => null, 'uri' => '/', 'domain' => null]] as $base) {
            if ($base['uri'] === null) {
                continue; // a prefix that cannot be read gives no base
            }
            $path = RelativeUrl::resolve($base['uri'], $pattern);
            $ids = $routes->matching($method, static fn (string $uri): bool => RoutePattern::matches($path, $uri));
            foreach (array_keys($routes->choose($ids, $base['domain'])->targets) as $id) {
                $found[$id] ??= $base['route'];
            }
        }

        return $found;
    }

    /** Whether a browser reads the target from the page's address: not a root path, only a query, or empty. */
    private function isRelative(string $target): bool
    {
        return $target !== '' && ! in_array($target[0], ['/', '\\', '?', '#'], true);
    }

    /** The URL path of a literal or pattern target: no query, no fragment, no trailing slash, and it has to start with `/`. */
    private function path(string $target): ?string
    {
        $path = preg_split('/[?#]/', $target, 2)[0];
        if (! str_starts_with($path, '/')) {
            return null;
        }

        return strlen($path) > 1 ? rtrim($path, '/') : $path;
    }

    /** @param  array{ability: string, model: string}  $can */
    private function authorizedBy(ProjectFiles $files, Graph $graph, string $element, string $file, int $line, array $can, ClassLocator $locator, ClassKinds $kinds): void
    {
        $policy = $locator->declaration($can['model']) === null ? null : $kinds->policyFor($can['model']);
        if ($policy === null) {
            return; // no policy to point at: the `visible_if` on the element is what is known
        }
        $class = $policy['class'];
        $declared = $locator->declaration($class);
        $evidence = $this->evidence($files, $file, $line);
        $graph->addNode(new Node(
            "policy:{$class}", NodeType::Policy, substr(strrchr('\\'.$class, '\\'), 1),
            $declared['file'] ?? null, $declared === null ? null : $declared['node']->name->getStartLine(),
            [], Confidence::Inferred, [$evidence],
        ));
        $graph->addEdge(new Edge($element, "policy:{$class}", EdgeType::AuthorizedBy, Confidence::Inferred, [$evidence], ['ability' => $can['ability'], 'via' => 'shared-prop']));
    }

    private function pages(ProjectFiles $files, Graph $graph): void
    {
        $props = $this->propsByPage($graph);
        $resolver = new PageResolver($files, AliasMap::for($files));

        foreach ($graph->nodes() as $node) {
            if ($node->type !== NodeType::Page || ! str_starts_with($node->id, self::PREFIX)) {
                continue;
            }
            $component = substr($node->id, strlen(self::PREFIX));
            $found = $resolver->resolve($component);
            $meta = ['component' => $component, ...($props[$node->id] ?? ['props_complete' => true])];

            if ($found === null) {
                $graph->addNode(new Node($node->id, NodeType::Page, $component, null, null, [...$meta, 'missing_component' => true], Confidence::Certain, [$node->evidence[0]]));

                continue;
            }

            $client = $this->client($found['file']);
            $graph->addNode(new Node(
                $node->id, NodeType::Page, $component, $found['file'], 1,
                array_filter([...$meta, 'client' => $client, 'file_via' => $found['via']], static fn ($value): bool => $value !== null),
                Confidence::Certain, [$this->evidence($files, $found['file'], 1)],
            ));
        }
    }

    /**
     * What every call that renders a page passes: all the keys, how each loads, and whether
     * every call listed its props as a plain array.
     *
     * @return array<string, array<string, mixed>>
     */
    private function propsByPage(Graph $graph): array
    {
        $byPage = [];
        foreach ($graph->edges() as $edge) {
            if ($edge->type->value !== 'renders' || ! str_starts_with($edge->to, self::PREFIX)) {
                continue;
            }
            $page = &$byPage[$edge->to];
            $page ??= ['props' => [], 'prop_flags' => [], 'props_complete' => true];

            foreach ($edge->meta['props'] ?? [] as $prop) {
                $page['props'][$prop] = true;
            }
            foreach ($edge->meta['prop_flags'] ?? [] as $prop => $flags) {
                $page['prop_flags'][$prop] = array_values(array_unique([...($page['prop_flags'][$prop] ?? []), ...$flags]));
            }
            $page['props_complete'] = $page['props_complete'] && ($edge->meta['props_complete'] ?? true);
            unset($page);
        }

        foreach ($byPage as &$page) {
            $keys = array_keys($page['props']);
            sort($keys, SORT_STRING);
            ksort($page['prop_flags'], SORT_STRING);
            $page = array_filter([...$page, 'props' => $keys], static fn ($value): bool => $value !== []);
        }

        return $byPage;
    }

    /** The client that renders a component file: the extension says it, the packages in `package.json` pick between versions. */
    private function client(string $file): ?string
    {
        $clients = $this->stack->inertiaClients ?? [];

        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'vue' => in_array('vue3', $clients, true) ? 'vue3' : (in_array('vue2', $clients, true) ? 'vue2' : 'vue'),
            'jsx', 'tsx' => 'react',
            'svelte' => 'svelte',
            default => count($clients) === 1 ? $clients[0] : null,
        };
    }

    /** @return array<string, array{ability: string, model: string}> */
    private function sharedProps(ProjectFiles $files, Graph $graph): array
    {
        $abilities = [];
        foreach ((new SharedProps($files))->all() as $shared) {
            $abilities = [...$abilities, ...$shared['abilities']];
            $graph->addNode(new Node(
                "middleware:{$shared['class']}", NodeType::Middleware, $shared['class'], $shared['file'], $shared['line'],
                array_filter(['inertia' => true, 'shared_props' => $shared['paths']], static fn ($value): bool => $value !== []),
                Confidence::Certain, [$this->evidence($files, $shared['file'], $shared['share'])],
            ));
        }

        return $abilities;
    }

    private function evidence(ProjectFiles $files, string $file, int $line): Evidence
    {
        $lines = SourceLines::split($files->read($file));

        return new Evidence($file, $line, self::NAME, $lines[$line - 1] ?? '');
    }
}
