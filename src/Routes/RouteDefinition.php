<?php

namespace Mapit\Routes;

/** One route as a reader found it. Pure data; `id()` follows graph schema section 6. */
final readonly class RouteDefinition
{
    /** @var list<string> */
    public array $methods;

    public string $uri;

    /**
     * @param  list<string>  $methods
     * @param  list<MiddlewareUse>  $middleware  in order, unique by id
     */
    public function __construct(
        array $methods,
        string $uri,
        public ?string $domain,
        public ?string $name,
        public RouteAction $action,
        public array $middleware,
        public ?string $file,
        public ?int $line,
        public string $snippet,
        /** Registered by a package or the framework, not by the app (runtime mode only). */
        public bool $vendor = false,
        /** Composer package name resolved from the action's path under `vendor/`. */
        public ?string $package = null,
        /** How the domain was written: `literal`, `env:<KEY>`, `config:<key>` or `expression`. Null when unknown. */
        public ?string $domainSource = null,
        /** Same values, set only when a group prefix was not a literal. */
        public ?string $prefixSource = null,
        /** A group prefix could not be read, so `uri` holds an unreadable segment (`{?}`, `{config(key)}`) where it would be (ADR 0034). */
        public bool $uriUnreadable = false,
        /** The `--host` whose run alone loaded this route (ADR 0042). */
        public ?string $readWithHost = null,
        /** The condition the route was read under, as the source prints it (`config('shop.beta')`); several are joined with ` && `. */
        public ?string $condition = null,
        /** `if`, `elseif`, `else`, `after-if` or `loop`: which branch of the condition read the route. */
        public ?string $branch = null,
        /** The file and line of the `if` that guards the route (or the file that holds it). */
        public ?array $conditionSite = null,
        /** `request_host`, `console`, `env_config` or `other` (`Support\ConditionKind`). */
        public ?string $conditionKind = null,
        /** Where the call that registers the route starts in its file (a byte offset); tells routes written on one line apart. */
        public ?int $definedAt = null,
        /**
         * Every condition the route was read under, outermost first (`text`, `branch`, `file`, `line`, `kind`, ...).
         * Not written to the graph: the doctor tells the conditions that decide a file load from those inside it.
         *
         * @var list<array<string, mixed>>
         */
        public array $conditions = [],
    ) {
        $this->methods = self::normalizeMethods($methods);
        $this->uri = self::normalizeUri($uri);
    }

    public function id(): string
    {
        return 'route:'.implode('|', $this->methods).':'.($this->domain ?? '').$this->uri;
    }

    /** Segment for a prefix that is an expression Mapit cannot name. Never a real URI segment. */
    public const UNREADABLE_SEGMENT = '{?}';

    /**
     * The segment that stands for a prefix that could not be read: `{config(key)}` or `{env(KEY)}` for a
     * plain call with a literal key (the same on every machine, and different for different keys), else `{?}`.
     *
     * @param  string  $source  `env:<KEY>`, `config:<key>` or `expression`
     */
    public static function unreadableSegment(string $source): string
    {
        return preg_match('/^(env|config):([\w.\-]+)$/', $source, $m) === 1 ? "{{$m[1]}({$m[2]})}" : self::UNREADABLE_SEGMENT;
    }

    /** Whether a URI segment is one written by `unreadableSegment()`. A route parameter never has parentheses. */
    public static function isUnreadableSegment(string $segment): bool
    {
        return $segment === self::UNREADABLE_SEGMENT || preg_match('/^\{(?:env|config)\([\w.\-]+\)\}$/', $segment) === 1;
    }

    /** @return list<string> the parameter names of a wildcard domain (`{tenant}.example.test` gives `tenant`) */
    public function domainParams(): array
    {
        if ($this->domain === null || $this->domainSource !== 'literal') {
            return [];
        }
        preg_match_all('/\{(\w+)\??\}/', $this->domain, $m);

        return array_values(array_unique($m[1]));
    }

    /** @param  list<string>  $methods @return list<string> upper-case, sorted, HEAD dropped when GET is present */
    public static function normalizeMethods(array $methods): array
    {
        $methods = array_values(array_unique(array_map('strtoupper', $methods)));
        if (in_array('GET', $methods, true)) {
            $methods = array_values(array_diff($methods, ['HEAD']));
        }
        sort($methods, SORT_STRING);

        return $methods;
    }

    /** Leading `/`, no trailing slash (except `/`). */
    public static function normalizeUri(string $uri): string
    {
        $trimmed = trim($uri, '/');

        return $trimmed === '' ? '/' : '/'.$trimmed;
    }

    public function with(?string $file, ?int $line, ?string $snippet = null, ?RouteAction $action = null, ?array $middleware = null): self
    {
        return new self(
            $this->methods, $this->uri, $this->domain, $this->name,
            $action ?? $this->action, $middleware ?? $this->middleware,
            $file, $line, $snippet ?? $this->snippet,
            $this->vendor, $this->package,
            $this->domainSource, $this->prefixSource, $this->uriUnreadable,
            $this->readWithHost, $this->condition, $this->branch, $this->conditionSite, $this->conditionKind, $this->definedAt, $this->conditions,
        );
    }

    /** The same route with the condition meta set (all null: read plain). */
    public function withCondition(?string $condition, ?string $branch, ?array $conditionSite, ?string $conditionKind, array $conditions = []): self
    {
        return new self(
            $this->methods, $this->uri, $this->domain, $this->name, $this->action, $this->middleware,
            $this->file, $this->line, $this->snippet, $this->vendor, $this->package,
            $this->domainSource, $this->prefixSource, $this->uriUnreadable,
            $this->readWithHost, $condition, $branch, $conditionSite, $conditionKind, $this->definedAt, $conditions,
        );
    }

    /** The same route, marked as loaded only by the run for `$host`. */
    public function readWith(string $host): self
    {
        return new self(
            $this->methods, $this->uri, $this->domain, $this->name, $this->action, $this->middleware,
            $this->file, $this->line, $this->snippet, $this->vendor, $this->package,
            $this->domainSource, $this->prefixSource, $this->uriUnreadable,
            $host, $this->condition, $this->branch, $this->conditionSite, $this->conditionKind, $this->definedAt, $this->conditions,
        );
    }
}
