<?php

namespace Mapit\Extractors;

use Illuminate\Contracts\Foundation\Application;
use Mapit\Controllers\ClassKinds;
use Mapit\Detect\Stack;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Inertia\PropReader;
use Mapit\Middleware\AccessRules;
use Mapit\Middleware\MiddlewareRegistry;
use Mapit\Resolve\RouteMatcher;
use Mapit\Routes\ClassLocator;
use Mapit\Routes\HostRoutes;
use Mapit\Routes\MiddlewareUse;
use Mapit\Routes\RouteDefinition;
use Mapit\Routes\RouteOrigins;
use Mapit\Routes\RouteSource;
use Mapit\Routes\RouteVariants;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Routes\StaticFallback;
use Mapit\Support\ProjectFiles;
use Mapit\Support\SourceLines;
use Throwable;

/**
 * Routes, the actions that handle them and the middleware that protects them
 * (ADR 0006). Reads the booted Router when given one and falls back to parsing
 * `routes/*.php`; both produce the same `RouteDefinition`s, so the graph does not
 * depend on which source was used.
 *
 * Nodes: `route`, `controller_action`, `middleware`, `page`.
 * Edges: `renders` (route -> page), `handled_by` (route -> controller_action), `protected_by` (route -> middleware).
 */
final class RouteExtractor implements Extractor
{
    private const NAME = 'RouteExtractor';

    private ?string $fallbackReason = null;

    /** @var list<array<string, mixed>> */
    private array $sites = [];

    /** @var array<string, list<string>> */
    private array $siteRoutes = [];

    public function __construct(private readonly ?RuntimeRouteReader $runtime = null) {}

    /** Why the last `extract()` read route files instead of the router; null when it used the router. */
    public function fallbackReason(): ?string
    {
        return $this->fallbackReason;
    }

    /** @return array{files: int, routes: int} routes added from files the router did not register */
    public function fallbackReport(): array
    {
        return $this->runtime?->fallbackReport() ?? ['files' => 0, 'routes' => 0];
    }

    /** @return list<array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null}> route files the router registered nothing from */
    public function unregisteredFiles(): array
    {
        return $this->runtime?->unregisteredFiles() ?? [];
    }

    /** @return array{mode: string, untraced: int}|null how the last `extract()` traced registration sites */
    public function originsReport(): ?array
    {
        return $this->runtime?->originsReport();
    }

    /** @return list<array<string, mixed>> the places of the last `extract()` that generate or registered routes */
    public function sitesReport(): array
    {
        return $this->sites;
    }

    /** @return array<string, list<string>> the ids of the `dynamic` routes at each of those places, by `file:line` */
    public function siteRoutes(): array
    {
        return $this->siteRoutes;
    }

    public function readsRouter(): bool
    {
        return $this->runtime !== null;
    }

    public static function forApplication(Application $app): self
    {
        return new self(new RuntimeRouteReader(
            $app->make('router'), $app->basePath(), $app->make(HostRoutes::class), $app->make(StaticFallback::class),
            $app->make(RouteOrigins::class), $app->routesAreCached(),
        ));
    }

    public function supports(Stack $stack): bool
    {
        return true;
    }

    public function extract(ProjectFiles $files, Graph $graph): void
    {
        $static = [];
        $definitions = RouteSource::definitions($files, $this->runtime, $this->fallbackReason, function (array $found) use (&$static): void {
            $static = $found;
        });
        $this->sites = $static;
        $this->siteRoutes = [];
        if ($this->runtime !== null && $this->fallbackReason === null) {
            // Nothing traced (cached routes, or a scan run from another process): no site says how many it gave.
            $traced = array_filter($definitions, static fn (RouteDefinition $d): bool => isset($d->origin['registered_at'])) !== [];
            $this->sites = RouteOrigins::sites($definitions, $static, $traced);
            $this->siteRoutes = $traced ? RouteOrigins::assign($definitions, $static) : [];
        }

        $locator = new ClassLocator($files);
        $registry = new MiddlewareRegistry($files);
        $rules = new AccessRules($registry, $locator);
        $kinds = new ClassKinds($locator, $files);
        $redirects = [];
        $variants = RouteVariants::mark($definitions);
        foreach ($definitions as $definition) {
            $evidence = $this->add($definition, $locator, $registry, $rules, $kinds, $files, $graph, $variants[$definition->id()] ?? []);
            if ($evidence === null) {
                continue;
            }
            if ($definition->action->isRedirect()) {
                $redirects[] = [$definition, $evidence];
            }
        }

        // Redirect targets are resolved once every route is known.
        $matcher = new RouteMatcher($graph->nodes());
        $domains = RouteMatcher::domainsOf($graph->nodes());
        foreach ($redirects as [$definition, $evidence]) {
            $this->addRedirect($definition, $evidence, $matcher, $domains, $graph);
        }
    }

    /** @return Evidence|null the route's evidence, or null when the route had nothing to cite and was skipped */
    private function add(RouteDefinition $route, ClassLocator $locator, MiddlewareRegistry $registry, AccessRules $rules, ClassKinds $kinds, ProjectFiles $files, Graph $graph, array $variants = []): ?Evidence
    {
        $evidence = $this->evidence($route->file, $route->line, $route->snippet);
        $routeEvidence = $evidence ?? $this->actionEvidence($route);
        if ($routeEvidence === null) {
            return null;
        }

        $action = $route->action;
        $access = [];
        foreach ($route->middleware as $position => $use) {
            $name = preg_replace('/^middleware:(group:)?/', '', $use->id);
            $access[$position] = array_map(
                static fn (array $rule): array => $use->inferred ? [...$rule, 'confidence' => 'inferred'] : $rule,
                $rules->for($name, $use->parameters),
            );
        }
        $flat = array_merge([], ...$access);
        $certain = array_filter($flat, static fn (array $rule): bool => $rule['confidence'] === 'certain');

        $meta = array_filter([
            'methods' => $route->methods,
            'uri' => $route->uri,
            'name' => $route->name,
            'domain' => $route->domain,
            'domain_source' => $route->domain === null ? null : $route->domainSource,
            'domain_params' => $route->domainParams(),
            'prefix_source' => $route->prefixSource,
            'uri_unreadable' => $route->uriUnreadable ? true : null,
            'view' => $action->isView() ? $action->target : null,
            'inertia' => $action->isInertia() ? $action->target : null,
            'redirect' => $action->isRedirect() ? $action->target : null,
            'status' => $action->isRedirect() ? $action->status : null,
            'vendor' => $route->vendor ? true : null,
            'package' => $route->package,
            'read_with_host' => $route->readWithHost,
            'condition' => $route->condition,
            'branch' => $route->branch,
            'condition_site' => $route->conditionSite,
            'condition_kind' => $route->conditionKind,
            'condition_conflict' => $route->conditionConflict,
            'variants' => $variants['variants'] ?? null,
            'variant_of' => $variants['variant_of'] ?? null,
            'dynamic' => $route->dynamic ? true : null,
            'not_registered_at_runtime' => $route->notRegistered ? true : null,
            'not_registered_reason' => $route->notRegistered ? ($route->condition === null ? 'unknown' : 'condition') : null,
            'roles' => $this->values($certain, 'roles', 'role'),
            'abilities' => $this->values($certain, 'abilities', 'permission', 'can'),
        ], static fn ($v): bool => $v !== null && $v !== []) + ($route->origin ?? []);

        $listed = [];
        foreach ($access as $position => $own) {
            foreach ($own as $rule) {
                $listed[] = ['middleware' => $this->middlewareId($route->middleware[$position], $registry), ...$rule];
            }
        }
        if ($listed !== []) {
            $meta['access'] = $listed;
        }

        $graph->addNode(new Node(
            $route->id(), NodeType::Route, implode('|', $route->methods).' '.$route->uri,
            $evidence === null ? null : $route->file, $evidence === null ? null : $route->line,
            $meta, $route->notRegistered ? Confidence::Inferred : Confidence::Certain, [$routeEvidence],
        ));

        if ($action->isView()) {
            $this->addView($route, $routeEvidence, $graph);
        } elseif ($action->isInertia()) {
            $this->addInertia($route, $routeEvidence, $graph);
        } elseif ($action->isComponent()) {
            $this->addComponent($route, $routeEvidence, $locator, $files, $graph);
        } else {
            $this->addAction($route, $routeEvidence, $locator, $files, $graph);
        }

        foreach ($route->middleware as $position => $use) {
            $this->addMiddleware($route, $use, $position, $access[$position], $locator, $registry, $files, $graph);
            foreach ($access[$position] as $rule) {
                $this->addPolicy($route, $use, $rule, $locator, $kinds, $graph);
            }
        }

        return $routeEvidence;
    }

    /** `Route::view()`: the route renders a page. No controller_action; the page node is a reference until BladeExtractor defines it. */
    private function addView(RouteDefinition $route, Evidence $evidence, Graph $graph): void
    {
        $page = 'page:'.$route->action->target;

        $graph->addNode(new Node($page, NodeType::Page, $route->action->target, null, null, [], Confidence::Certain, [$evidence]));
        $graph->addEdge(new Edge($route->id(), $page, EdgeType::Renders, Confidence::Certain, [$evidence], ['via' => 'Route::view']));
    }

    /** A full-page component is the page itself: no controller_action. */
    private function addComponent(RouteDefinition $route, Evidence $routeEvidence, ClassLocator $locator, ProjectFiles $files, Graph $graph): void
    {
        $class = $route->action->class;
        $declared = $route->vendor ? null : $locator->declaration($class);
        $file = $declared['file'] ?? null;
        $line = $declared === null ? null : $declared['node']->name->getStartLine();
        $evidence = [$routeEvidence];
        if ($file !== null) {
            array_unshift($evidence, new Evidence($file, $line, self::NAME, $this->sourceLine($files, $file, $line)));
        }

        $page = "page:livewire::{$class}";
        $meta = ['livewire' => true, 'class' => $class]
            + ($route->vendor ? array_filter(['vendor' => true, 'package' => $route->package]) : []);
        $graph->addNode(new Node($page, NodeType::Page, substr(strrchr('\\'.$class, '\\'), 1), $file, $line, $meta, Confidence::Certain, $evidence));
        $graph->addEdge(new Edge($route->id(), $page, EdgeType::Renders, Confidence::Certain, [$routeEvidence], ['via' => 'livewire']));
    }

    /** `Route::inertia()`: the route renders an Inertia page. InertiaExtractor adds the component file. */
    private function addInertia(RouteDefinition $route, Evidence $evidence, Graph $graph): void
    {
        $component = $route->action->target;
        $page = "page:inertia::{$component}";

        $graph->addNode(new Node($page, NodeType::Page, $component, null, null, [], Confidence::Certain, [$evidence]));
        $graph->addEdge(new Edge($route->id(), $page, EdgeType::Renders, Confidence::Certain, [$evidence], PropReader::meta('Route::inertia', $route->action->props)));
    }

    /**
     * `Route::redirect()`: navigates_to the route that serves the destination, matched as a link on the
     * redirect's own domain would be (ADR 0034). A full URL outside the app's domains has no route to
     * point at (meta only). A path nothing serves becomes an unresolved placeholder (`route:?:<path>`)
     * and the edge is `inferred`; several matches are all linked, `inferred`.
     *
     * @param  list<string>  $domains
     */
    private function addRedirect(RouteDefinition $route, Evidence $evidence, RouteMatcher $matcher, array $domains, Graph $graph): void
    {
        $destination = $route->action->target;
        $meta = ['via' => 'redirect', 'status' => $route->action->status];
        $host = $route->domain;
        $asked = $destination;
        if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $destination)) {
            // A browser reads `\` as `/`, so it is read that way before the host is.
            $asked = str_replace('\\', '/', $destination);
            $host = strtolower((string) parse_url($asked, PHP_URL_HOST));
            if (! RouteMatcher::serves($domains, $host)) {
                return;
            }
            $meta['href'] = $destination;
        }

        $uri = RouteDefinition::normalizeUri((string) (parse_url($asked, PHP_URL_PATH) ?? '/'));
        // `home` is sent as written, so the browser resolves it against the redirect's own URL: the
        // resolver does that, as it does for a relative link on a page.
        if ($destination !== '' && ! str_starts_with($destination, '/') && ! preg_match('#^([a-z][a-z0-9+.-]*:|[?\#\\\\])#i', $destination)) {
            $placeholder = "route:?:{$uri}";
            $graph->addNode(new Node($placeholder, NodeType::Route, $uri, null, null, ['uri' => $uri], Confidence::Certain, [$evidence]));
            $graph->addEdge(new Edge($route->id(), $placeholder, EdgeType::NavigatesTo, Confidence::Certain, [$evidence], $meta + ['href' => $destination, 'relative' => true]));

            return;
        }
        $match = $matcher->match('GET', $uri, $host);
        $several = count($match->several) > RouteMatcher::MAX_TARGETS ? [] : $match->several;
        $targets = $match->targets === [] ? $several : array_keys($match->targets);
        sort($targets, SORT_STRING);

        $confidence = count($targets) === 1 && ! $match->inferred ? Confidence::Certain : Confidence::Inferred;
        if ($targets === []) {
            $placeholder = "route:?:{$uri}";
            $graph->addNode(new Node($placeholder, NodeType::Route, $uri, null, null, ['unresolved' => true, 'uri' => $uri], Confidence::Inferred, [$evidence]));
            $targets = [$placeholder];
        }

        foreach ($targets as $target) {
            if ($target === $route->id()) {
                continue;
            }
            $graph->addEdge(new Edge($route->id(), $target, EdgeType::NavigatesTo, $confidence, [$evidence], $meta));
        }
    }

    private function addAction(RouteDefinition $route, Evidence $routeEvidence, ClassLocator $locator, ProjectFiles $files, Graph $graph): void
    {
        $action = $route->action;
        $id = $action->nodeId();
        if ($id === null) {
            return; // not resolvable statically: no node, no edge
        }

        if ($route->vendor) {
            // A package's controller: a node so the edge is valid, nothing deeper. Its file is not the app's to analyse.
            $short = $action->isClosure() ? 'closure' : substr(strrchr('\\'.$action->class, '\\'), 1)."@{$action->method}";
            $graph->addNode(new Node(
                $id, NodeType::ControllerAction, $short, null, null,
                array_filter(['class' => $action->class, 'method' => $action->method, 'closure' => $action->isClosure() ? true : null, 'vendor' => true, 'package' => $route->package], static fn ($v): bool => $v !== null),
                Confidence::Certain, [$routeEvidence],
            ));
            $graph->addEdge(new Edge($route->id(), $id, EdgeType::HandledBy, Confidence::Certain, [$routeEvidence]));

            return;
        }

        if ($action->isClosure()) {
            $closure = new Evidence($action->file, $action->line, self::NAME, $this->sourceLine($files, $action->file, $action->line));
            $graph->addNode(new Node($id, NodeType::ControllerAction, 'closure', $action->file, $action->line, ['closure' => true], Confidence::Certain, [$closure]));
        } else {
            $at = $action->file !== null && $action->line !== null
                ? ['file' => $action->file, 'line' => $action->line]
                : $locator->method($action->class, $action->method);
            $evidence = [$routeEvidence];
            if ($at !== null) {
                array_unshift($evidence, new Evidence($at['file'], $at['line'], self::NAME, $this->sourceLine($files, $at['file'], $at['line'])));
            }
            $short = substr(strrchr('\\'.$action->class, '\\'), 1);
            $graph->addNode(new Node(
                $id, NodeType::ControllerAction, "{$short}@{$action->method}",
                $at['file'] ?? null, $at['line'] ?? null,
                ['class' => $action->class, 'method' => $action->method],
                $action->inferred ? Confidence::Inferred : Confidence::Certain,
                $evidence,
            ));
        }

        $graph->addEdge(new Edge(
            $route->id(), $id, EdgeType::HandledBy,
            $action->inferred ? Confidence::Inferred : Confidence::Certain,
            [$routeEvidence],
        ));
    }

    private function addMiddleware(RouteDefinition $route, MiddlewareUse $use, int $position, array $access, ClassLocator $locator, MiddlewareRegistry $registry, ProjectFiles $files, Graph $graph): void
    {
        $evidence = new Evidence($use->file, $use->line, self::NAME, $use->snippet);
        $confidence = $use->inferred ? Confidence::Inferred : Confidence::Certain;
        $label = substr($use->id, strlen('middleware:'));
        $name = str_starts_with($label, 'group:') ? substr($label, 6) : $label;
        $id = $this->middlewareId($use, $registry);
        $label = substr($id, strlen('middleware:'));

        $meta = [];
        $found = [$evidence];
        $file = $line = null;
        $group = $registry->group($name);
        if (str_starts_with($label, 'group:')) {
            $meta = ['group' => $name];
            if ($group !== null) {
                $meta['members'] = $group['members'];
                if ($group['partial']) {
                    $meta['partial'] = true;
                }
                if ($group['file'] !== null) {
                    $found[] = new Evidence($group['file'], $group['line'], self::NAME, $this->sourceLine($files, $group['file'], $group['line']));
                }
            }
        } elseif (($resolved = $registry->resolve($name)) !== null) {
            $meta = ['class' => $resolved['class'], 'via' => $resolved['via']];
            if ($resolved['file'] !== null) {
                $found[] = new Evidence($resolved['file'], $resolved['line'], self::NAME, $this->sourceLine($files, $resolved['file'], $resolved['line']));
            }
            $declared = $locator->declaration($resolved['class']);
            if ($declared !== null) {
                ['file' => $file, 'node' => $node] = $declared;
                $line = $node->getStartLine();
            }
        }

        $graph->addNode(new Node($id, NodeType::Middleware, $label, $file, $line, $meta, $confidence, $found));
        $graph->addEdge(new Edge(
            $route->id(), $id, EdgeType::ProtectedBy, $confidence, [$evidence],
            array_filter([
                'roles' => $this->values($access, 'roles', 'role', 'role_or_permission'),
                'abilities' => $this->values($access, 'abilities', 'permission', 'role_or_permission', 'can'),
                'access_via' => implode(',', array_unique(array_column($access, 'via'))),
            ]) + ['parameters' => $use->parameters, 'position' => $position],
        ));
    }

    private function middlewareId(MiddlewareUse $use, MiddlewareRegistry $registry): string
    {
        $name = preg_replace('/^middleware:(group:)?/', '', $use->id);

        return $registry->group($name) === null ? $use->id : "middleware:group:{$name}";
    }

    /**
     * The distinct names of one kind across the rules of the given modes.
     *
     * @return list<string>
     */
    private function values(array $rules, string $key, string ...$modes): array
    {
        $values = [];
        foreach ($rules as $rule) {
            if (in_array($rule['mode'], $modes, true)) {
                $values = [...$values, ...$rule[$key]];
            }
        }
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);

        return $values;
    }

    /**
     * `can:update,post`: authorized by the model's policy. A model named by class is
     * explicit; one guessed from the parameter name is `inferred`.
     */
    private function addPolicy(RouteDefinition $route, MiddlewareUse $use, array $rule, ClassLocator $locator, ClassKinds $kinds, Graph $graph): void
    {
        if ($rule['mode'] !== 'can' || ! isset($rule['subject'])) {
            return;
        }
        $guessed = ! str_contains($rule['subject'], '\\');
        $model = $guessed ? 'App\\Models\\'.ucfirst($rule['subject']) : $rule['subject'];
        $policy = $locator->declaration($model) === null ? null : $kinds->policyFor($model);
        if ($policy === null) {
            return;
        }

        $class = $policy['class'];
        $declared = $locator->declaration($class);
        $evidence = new Evidence($use->file, $use->line, self::NAME, $use->snippet);
        $confidence = $guessed || $use->inferred ? Confidence::Inferred : Confidence::Certain;

        $graph->addNode(new Node(
            "policy:{$class}", NodeType::Policy, substr(strrchr('\\'.$class, '\\'), 1),
            $declared['file'] ?? null, $declared === null ? null : $declared['node']->name->getStartLine(),
            [], $confidence, [$evidence],
        ));
        $graph->addEdge(new Edge(
            $route->id(), "policy:{$class}", EdgeType::AuthorizedBy, $confidence, [$evidence],
            ['ability' => $rule['abilities'][0], 'via' => $guessed ? 'variable-name' : $policy['via']],
        ));
    }

    private function evidence(?string $file, ?int $line, string $snippet): ?Evidence
    {
        return $file === null || $line === null ? null : new Evidence($file, $line, self::NAME, $snippet);
    }

    private function actionEvidence(RouteDefinition $route): ?Evidence
    {
        $action = $route->action;

        return $action->file === null || $action->line === null
            ? null
            : new Evidence($action->file, $action->line, self::NAME, $route->snippet);
    }

    private function sourceLine(ProjectFiles $files, string $file, int $line): string
    {
        try {
            return SourceLines::split($files->read($file))[$line - 1] ?? '';
        } catch (Throwable) {
            return '';
        }
    }
}
