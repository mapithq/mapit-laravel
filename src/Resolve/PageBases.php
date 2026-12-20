<?php

namespace Mapit\Resolve;

use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Support\ProjectFiles;

/**
 * The routes that serve a page, which give a link on it its domain and the base of a relative href
 * (ADR 0034): the routes that `render` it, directly or through a controller action, and those of the
 * pages that include it, at most three levels up. Each page is worked out once.
 */
final class PageBases
{
    private const LEVELS = 3;

    /** @var array<string, array{uri: string|null, domain: string|null}> by route id; a null URI cannot be read */
    private array $routes = [];

    /** @var array<string, list<string>> page => the routes and controller actions that render it */
    private array $renderedBy = [];

    /** @var array<string, list<string>> controller action => the routes it handles */
    private array $handles = [];

    /** @var array<string, list<string>> page => the pages that include it */
    private array $users = [];

    /** @var array<string, list<string>> page => the pages it includes */
    private array $parts = [];

    /** @var array<string, string> element => the page that contains it */
    private array $pageOf = [];

    /** @var array<string, string> page => its view file */
    private array $views = [];

    /** @var array<string, list<array{route: string, uri: string|null, domain: string|null}>> */
    private array $bases = [];

    /** @var array<string, true>|null pages of a document that has a `<base href>` */
    private ?array $based = null;

    /** Whether a view that holds the Inertia root element is one of those; set with `$based`. */
    private bool $inertiaBased = false;

    /**
     * @param  iterable<Node>  $nodes
     * @param  iterable<Edge>  $edges
     * @param  ProjectFiles|null  $files  to look for `<base href>`
     */
    public function __construct(iterable $nodes, iterable $edges, private readonly ?ProjectFiles $files = null)
    {
        foreach ($nodes as $node) {
            if ($node->type === NodeType::Route && ! str_starts_with($node->id, 'route:?:') && isset($node->meta['uri'])) {
                $this->routes[Node::canonicalId($node->id)] = [
                    'uri' => isset($node->meta['uri_unreadable']) ? null : (string) $node->meta['uri'],
                    'domain' => $node->meta['domain'] ?? null,
                ];
            }
            if ($node->type === NodeType::Page && $node->file !== null) {
                $this->views[self::page($node->id)] = $node->file;
            }
        }
        foreach ($edges as $edge) {
            match ($edge->type) {
                EdgeType::Renders => $this->renderedBy[self::page($edge->to)][] = Node::canonicalId($edge->from),
                EdgeType::HandledBy => $this->handles[Node::canonicalId($edge->to)][] = Node::canonicalId($edge->from),
                EdgeType::Contains => $this->pageOf[Node::canonicalId($edge->to)] = self::page($edge->from),
                EdgeType::Includes => [$this->users[self::page($edge->to)][] = self::page($edge->from), $this->parts[self::page($edge->from)][] = self::page($edge->to)],
                default => null,
            };
        }
    }

    public function pageOf(string $element): ?string
    {
        return $this->pageOf[Node::canonicalId($element)] ?? null;
    }

    /**
     * Sorted by route id. A route with an optional last parameter is served with and without it, so it
     * gives one base for each.
     *
     * @return list<array{route: string, uri: string|null, domain: string|null}>
     */
    public function of(string $page): array
    {
        $page = self::page($page);
        if (isset($this->bases[$page])) {
            return $this->bases[$page];
        }

        $routes = [];
        foreach ($this->up($page, self::LEVELS) as $user) {
            foreach ($this->renderedBy[$user] ?? [] as $from) {
                foreach (isset($this->routes[$from]) ? [$from] : ($this->handles[$from] ?? []) as $route) {
                    if (isset($this->routes[$route])) {
                        $routes[$route] = true;
                    }
                }
            }
        }
        ksort($routes, SORT_STRING);

        $bases = [];
        foreach (array_keys($routes) as $route) {
            array_push($bases, ...$this->route((string) $route));
        }

        return $this->bases[$page] = $bases;
    }

    /**
     * The bases one route gives: what a redirect is relative to.
     *
     * @return list<array{route: string, uri: string|null, domain: string|null}>
     */
    public function route(string $id): array
    {
        $route = $this->routes[Node::canonicalId($id)] ?? null;
        if ($route === null) {
            return [];
        }
        $uris = [$route['uri']];
        for ($uri = $route['uri']; $uri !== null && preg_match('#^(.*)/\{[^{}/]+\?\}$#', $uri, $m) === 1; $uri = $m[1]) {
            $uris[] = $m[1] === '' ? '/' : $m[1];
        }

        return array_map(static fn (?string $uri): array => ['route' => $id, 'uri' => $uri, 'domain' => $route['domain']], $uris);
    }

    /**
     * The domains a page is served on; null stands for "not known". Never empty.
     *
     * @return list<string|null>
     */
    public function domains(string $page): array
    {
        return array_values(array_unique(array_column($this->of($page), 'domain'), SORT_REGULAR)) ?: [null];
    }

    /**
     * Whether the document a page is part of has a `<base href>`, which changes what a relative link
     * means. Mapit does not model it. An Inertia page is part of the root view (`@inertia`,
     * `<x-inertia::app>`), and which root view renders it is not known, so one with a `<base href>` counts.
     */
    public function hasBaseTag(string $page): bool
    {
        if ($this->based === null) {
            $this->based = [];
            foreach ($this->views as $view => $file) {
                if ($this->files !== null && str_ends_with($file, '.blade.php') && $this->declaresBase($this->files->read($file))) {
                    foreach ($this->down($this->up($view)) as $member) {
                        $this->based[$member] = true;
                    }
                }
            }
            foreach (array_keys($this->based) as $member) {
                $file = $this->views[$member] ?? null;
                if ($file !== null && $this->rendersInertia($this->files->read($file))) {
                    $this->inertiaBased = true;
                }
            }
        }

        return str_contains($page, 'inertia::') ? $this->inertiaBased : isset($this->based[self::page($page)]);
    }

    private function declaresBase(string $source): bool
    {
        return preg_match('/<base\s[^>]*(?<![\w-]):?href\s*=/i', $this->markup($source)) === 1;
    }

    /** `@inertia` and `<x-inertia::app>`, not `@inertiaHead`. */
    private function rendersInertia(string $source): bool
    {
        return preg_match('/(?<!@)@inertia(?!\w)|<x-inertia::app(?![\w.-])/', $this->markup($source)) === 1;
    }

    /** The source without its Blade and HTML comments. */
    private function markup(string $source): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}|<!--.*?-->/s', '', $source);
    }

    /**
     * The page and the pages that use it.
     *
     * @return list<string>
     */
    private function up(string $page, ?int $levels = null): array
    {
        return $this->walk($this->users, [$page], $levels);
    }

    /**
     * @param  list<string>  $pages
     * @return list<string> the pages and everything they include
     */
    private function down(array $pages): array
    {
        return $this->walk($this->parts, $pages);
    }

    /**
     * @param  array<string, list<string>>  $next
     * @param  list<string>  $from
     * @return list<string>
     */
    private function walk(array $next, array $from, ?int $levels = null): array
    {
        $seen = array_fill_keys($from, true);
        for ($level = 0; $from !== [] && ($levels === null || $level < $levels); $level++) {
            $reached = [];
            foreach ($from as $page) {
                foreach ($next[$page] ?? [] as $other) {
                    if (! isset($seen[$other])) {
                        $seen[$other] = true;
                        $reached[] = $other;
                    }
                }
            }
            $from = $reached;
        }

        return array_keys($seen);
    }

    /** A view name written `a/b` is the page `a.b`, which the resolver renames it to. */
    private static function page(string $id): string
    {
        $id = Node::canonicalId($id);

        return str_contains($id, '::') ? $id : str_replace('/', '.', $id);
    }
}
