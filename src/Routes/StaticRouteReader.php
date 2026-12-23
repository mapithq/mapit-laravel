<?php

namespace Mapit\Routes;

use Illuminate\Support\Str;
use Mapit\Inertia\PropReader;
use Mapit\Support\AppFunctions;
use Mapit\Support\ConditionKind;
use Mapit\Support\PhpParserFactory;
use Mapit\Support\ProjectFiles;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reads routes from `routes/*.php` by AST only (ADR 0006). Starts from the files
 * `bootstrap/app.php` registers in `withRouting(web:, api:)`, the closure of
 * `withRouting(then:)` or `withRouting(using:)`, and the route calls of a
 * `RouteServiceProvider` (`boot()`, `map()`, the closure of `$this->routes()` and the
 * methods they call). Without any of them it uses `routes/web.php` and `routes/api.php`
 * by convention, and the group edges are `inferred`. It follows `Route::` chains,
 * groups, `require`d route files and resources (ADR 0034).
 *
 * What it cannot read (dynamic URIs, a `then:` that is not a closure) is skipped,
 * never guessed.
 */
final class StaticRouteReader
{
    private const REGISTER = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match'];

    private const OTHER_TERMINALS = ['resource', 'apiResource', 'resources', 'apiResources', 'singleton', 'apiSingleton', 'view', 'inertia', 'redirect', 'permanentRedirect', 'group'];

    /** Calls that only set what the routes of a group share: a chain of them can be kept in a variable. */
    private const ATTRIBUTES = ['prefix', 'name', 'as', 'domain', 'namespace', 'controller', 'middleware', 'withoutMiddleware'];

    private const ANY_VERBS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** verb => [http methods, uri suffix] */
    private const RESOURCE_VERBS = [
        'index' => [['GET'], ''],
        'create' => [['GET'], '/create'],
        'store' => [['POST'], ''],
        'show' => [['GET'], '/{p}'],
        'edit' => [['GET'], '/{p}/edit'],
        'update' => [['PUT', 'PATCH'], '/{p}'],
        'destroy' => [['DELETE'], '/{p}'],
    ];

    /** verb => [http methods, uri suffix] (no wildcard: a singleton has one instance) */
    private const SINGLETON_VERBS = [
        'show' => [['GET'], ''],
        'create' => [['GET'], '/create'],
        'store' => [['POST'], ''],
        'edit' => [['GET'], '/edit'],
        'update' => [['PUT', 'PATCH'], ''],
        'destroy' => [['DELETE'], ''],
    ];

    private ProjectFiles $files;

    /** @var list<string>|null */
    private ?array $resolvedAnyVerbs = null;

    /** @var list<RouteDefinition> */
    private array $routes = [];

    /** @var array<string, list<string>> */
    private array $lines = [];

    /** @var list<string> files being walked, to stop `require` cycles */
    private array $visiting = [];

    /** @var int route files walked so far (a provider that loads one has route calls) */
    private int $filesWalked = 0;

    /** @var array<string, Stmt\ClassMethod> the methods of the route service provider being read, by lower-case name */
    private array $providerMethods = [];

    /** @var list<string> provider methods being walked, to stop recursion */
    private array $providerVisiting = [];

    /**
     * Route chains kept in local variables (`$admin = Route::middleware('admin')->prefix($p);`), by variable
     * name: every context the variable may hold, because a condition may assign it again.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $variables = [];

    /** @var int provider methods walked for the provider being read, to cap a fan-out of calls */
    private int $providerWalks = 0;

    /** Provider methods one provider may walk, calls repeated by several callers included. */
    private const MAX_PROVIDER_WALKS = 500;

    /** @var bool the provider being read called `$this->routes()`: Laravel then never calls `map()` */
    private bool $routesCallSeen = false;

    /** @var int how many statements deep (if, foreach, ...) the walk is, in the current scope */
    private int $branch = 0;

    /** Conditions of one route that count: `meta.condition` joins at most this many, outermost first. */
    private const MAX_CONDITIONS = 3;

    /** A call that answers differently each time it runs: the same text twice is then not one condition. */
    private const CHANGING_CALL = '/\b(?:rand|mt_rand|random_int|random_bytes|lcg_value|uniqid|microtime|hrtime|time|now|shuffle|array_rand|inRandomOrder|random|uuid|ulid|lottery)\s*\(|\bLottery\b|\bStr::(?:random|uuid|ulid)\b/i';

    private ?AppFunctions $appFunctions = null;

    /** @var int|null where the call that registers the route being defined starts in its file: what tells two routes on one line apart */
    private ?int $terminalPos = null;

    /** @var \SplObjectStorage<RouteDefinition, list<array<string, mixed>>> every condition each route was read under */
    private \SplObjectStorage $condsOf;

    /**
     * @param  list<string>|null  $anyVerbs  the verbs `Route::any()` and `Route::redirect()` register,
     *                                       when the caller knows them (the booted router does)
     */
    public function __construct(private readonly ?array $anyVerbs = null) {}

    /** @return list<RouteDefinition> */
    public function read(ProjectFiles $files): array
    {
        $this->files = $files;
        $this->resolvedAnyVerbs = null;
        $this->routes = [];
        $this->lines = [];
        $this->visiting = [];
        $this->filesWalked = 0;
        $this->providerMethods = [];
        $this->providerVisiting = [];
        $this->variables = [];
        $this->branch = 0;
        $this->appFunctions = null;
        $this->condsOf = new \SplObjectStorage;

        $call = $this->routingCall($files);
        foreach ($call === null ? [] : $this->routingEntries($call) as $entry) {
            $this->walkEntry($entry);
        }

        // A provider with route calls replaces the `routes/web.php` convention (Laravel 10 and older).
        $provided = $this->readProviders($files);
        if ($call === null && $provided === 0) {
            foreach ($this->conventionEntries($files) as $entry) {
                $this->walkEntry($entry);
            }
        }

        return $this->unique(array_values(array_filter($this->routes, fn (RouteDefinition $route): bool => ! $this->contradictory($this->condsOf[$route] ?? []))));
    }

    // ---------------------------------------------------------------- entries

    private function routingCall(ProjectFiles $files): ?MethodCall
    {
        $bootstrap = 'bootstrap/app.php';
        if (! is_file($files->path($bootstrap))) {
            return null;
        }

        $stmts = PhpParserFactory::parse($files->read($bootstrap))->stmts;
        $call = (new NodeFinder)->findFirst($stmts, static fn (Node $n): bool => $n instanceof MethodCall
            && $n->name instanceof Node\Identifier && $n->name->toString() === 'withRouting');

        return $call instanceof MethodCall ? $call : null;
    }

    /**
     * `web:` and `api:` files, then the closure of `then:`. A closure in `using:` replaces all of them, as
     * `ApplicationBuilder::withRouting()` does, unless `then:` is a callable: then Laravel ignores `using:`
     * and builds `web:`, `api:` and `then:`. A `using:` that is not a closure cannot be read, so the other
     * arguments stand.
     *
     * @return list<array{file?: string, closure?: Expr, group?: string, prefix?: string, prefixSource?: ?string, groupFile?: string, groupLine?: int, groupSnippet?: string, inferred?: bool}>
     */
    private function routingEntries(MethodCall $call): array
    {
        $bootstrap = 'bootstrap/app.php';
        $named = [];
        foreach ($call->args as $arg) {
            if ($arg instanceof Arg && $arg->name !== null) {
                $named[$arg->name->toString()] = $arg;
            }
        }

        // Laravel: `is_null($using) && (web or api given) || is_callable($then)` builds the routes from web, api and then.
        $then = $named['then']->value ?? null;
        $thenCallable = $then !== null && ! ($then instanceof Expr\ConstFetch && $then->name->toLowerString() === 'null');
        $using = $named['using']->value ?? null;
        if (! $thenCallable && ($using instanceof Closure || $using instanceof ArrowFunction)) {
            return [['closure' => $using]];
        }

        $apiPrefix = 'api';
        $apiPrefixSource = null;
        if (isset($named['apiPrefix'])) {
            $value = $named['apiPrefix']->value;
            $literal = $this->literal($value);
            $apiPrefixSource = $literal === null ? $this->sourceOf($value) : null;
            $apiPrefix = $literal ?? RouteDefinition::unreadableSegment($apiPrefixSource);
        }

        $entries = [];
        foreach ($call->args as $arg) {
            $name = $arg instanceof Arg ? $arg->name?->toString() : null;
            if (! in_array($name, ['web', 'api'], true)) {
                continue;
            }
            foreach ($this->pathList($arg->value, $bootstrap) as $path) {
                $entries[] = [
                    'file' => $path,
                    'group' => $name,
                    'prefix' => $name === 'api' ? trim($apiPrefix, '/') : '',
                    'prefixSource' => $name === 'api' ? $apiPrefixSource : null,
                    'groupFile' => $bootstrap,
                    'groupLine' => $arg->getStartLine(),
                    'groupSnippet' => $this->lineOf($bootstrap, $arg->getStartLine()),
                    'inferred' => false,
                ];
            }
        }

        // The callback registers its own groups: `Route::middleware('web')->prefix(...)->group(...)`.
        if ($then instanceof Closure || $then instanceof ArrowFunction) {
            $entries[] = ['closure' => $then];
        }

        return $entries;
    }

    /** @return list<array{file: string, group: string, prefix: string, prefixSource: ?string, groupFile: string, groupLine: int, groupSnippet: string, inferred: bool}> */
    private function conventionEntries(ProjectFiles $files): array
    {
        $entries = [];
        foreach (['web' => 'routes/web.php', 'api' => 'routes/api.php'] as $group => $file) {
            if (is_file($files->path($file))) {
                $entries[] = [
                    'file' => $file,
                    'group' => $group,
                    'prefix' => $group === 'api' ? 'api' : '',
                    'prefixSource' => null,
                    'groupFile' => $file,
                    'groupLine' => 1,
                    'groupSnippet' => "convention: {$file} is loaded in the '{$group}' group",
                    'inferred' => true,
                ];
            }
        }

        return $entries;
    }

    /** @param  array<string, mixed>  $entry */
    private function walkEntry(array $entry): void
    {
        if (isset($entry['closure'])) {
            $closure = $entry['closure'];
            $this->scoped(fn () => $closure instanceof Closure
                ? $this->walk($closure->stmts, 'bootstrap/app.php', $this->context())
                : $this->walkExpr($closure->expr, 'bootstrap/app.php', $this->context()));

            return;
        }
        if (! in_array($entry['file'], $this->files->routes(), true)) {
            return;
        }
        $group = MiddlewareUse::group($entry['group'], $entry['groupFile'], $entry['groupLine'], $entry['groupSnippet'], $entry['inferred']);
        $this->walkFile($entry['file'], $this->context(prefix: $entry['prefix'], middleware: [$group], prefixSource: $entry['prefixSource']));
    }

    // -------------------------------------------------------------- providers

    /**
     * Reads the route service providers of the app: `app/Providers/*.php` classes that extend the
     * framework's `RouteServiceProvider` and are registered. Starts at `boot()` and `map()` and follows
     * `$this->routes(<closure>)` and the provider's own methods they call.
     *
     * @return int route definitions and route files the providers gave
     */
    private function readProviders(ProjectFiles $files): int
    {
        $count = 0;
        foreach ($files->app() as $file) {
            if (! str_starts_with($file, 'app/Providers/')) {
                continue;
            }
            $source = $files->read($file);
            if (! str_contains($source, 'RouteServiceProvider')) {
                continue;
            }
            $class = (new NodeFinder)->findFirst(PhpParserFactory::parse($source)->stmts, static fn (Node $n): bool => $n instanceof Stmt\Class_
                && $n->extends !== null && $n->extends->getLast() === 'RouteServiceProvider' && $n->namespacedName !== null);
            if (! $class instanceof Stmt\Class_ || ! $this->registered($class->namespacedName->toString())) {
                continue;
            }

            $this->providerMethods = [];
            foreach ($class->getMethods() as $method) {
                $this->providerMethods[$method->name->toLowerString()] = $method;
            }
            $before = count($this->routes) + $this->filesWalked;
            $this->providerWalks = 0;
            $this->routesCallSeen = false;
            $this->walkProviderMethod('boot', $file, $this->context());
            // `loadRoutes()` calls the `routes()` callback when there is one, else `map()`.
            if (! $this->routesCallSeen) {
                $this->walkProviderMethod('map', $file, $this->context());
            }
            $count += count($this->routes) + $this->filesWalked - $before;
        }
        $this->providerMethods = [];

        return $count;
    }

    /**
     * Whether the app lists the provider. With neither `bootstrap/providers.php` nor `config/app.php`
     * there is nothing to check, so it counts; a provider left over from an upgrade is not read.
     */
    private function registered(string $class): bool
    {
        $registries = array_values(array_filter(['bootstrap/providers.php', 'config/app.php'], fn (string $f): bool => is_file($this->files->path($f))));
        if ($registries === []) {
            return true;
        }

        foreach ([...$registries, 'bootstrap/app.php'] as $file) {
            if (! is_file($this->files->path($file))) {
                continue;
            }
            $names = (new NodeFinder)->find(PhpParserFactory::parse($this->files->read($file))->stmts, static fn (Node $n): bool => ($n instanceof Expr\ClassConstFetch
                && $n->class instanceof Node\Name && $n->name instanceof Node\Identifier && $n->name->toString() === 'class') || $n instanceof String_);
            foreach ($names as $node) {
                $name = $node instanceof String_ ? $node->value : $node->class->toString();
                if (ltrim($name, '\\') === $class) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Walks a method of the provider with the context of the call (a method called inside a group is in that
     * group) and its own variables. A method already being walked (a recursive call) is skipped, and so is
     * any call past the cap.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function walkProviderMethod(string $name, string $file, array $ctx): void
    {
        $method = $this->providerMethods[strtolower($name)] ?? null;
        if ($method === null || $method->stmts === null || in_array(strtolower($name), $this->providerVisiting, true)
            || ++$this->providerWalks > self::MAX_PROVIDER_WALKS) {
            return;
        }
        $this->providerVisiting[] = strtolower($name);
        $this->scoped(fn () => $this->walk($method->stmts, $file, $ctx));
        array_pop($this->providerVisiting);
    }

    /**
     * Walks the body of a closure. It has its own variables, except the ones it names in `use`.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function walkClosure(Closure $closure, string $file, array $ctx): void
    {
        $kept = [];
        foreach ($closure->uses as $use) {
            if (is_string($use->var->name) && isset($this->variables[$use->var->name])) {
                $kept[$use->var->name] = $this->variables[$use->var->name];
            }
        }
        $this->scoped(function () use ($closure, $file, $ctx, $kept): void {
            $this->variables = $kept;
            $this->walk($closure->stmts, $file, $ctx);
        });
    }

    /**
     * `$this->routes(function () { ... })` and `$this->mapWebRoutes()` inside a route service provider.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function providerCall(MethodCall $call, string $file, array $ctx): void
    {
        $name = $call->name->toString();
        $arg = $call->args[0] ?? null;
        $callback = $arg instanceof Arg ? $arg->value : null;

        if ($name === 'routes') {
            $this->routesCallSeen = true;
        }
        if ($name === 'routes' && $callback instanceof Closure) {
            $this->walkClosure($callback, $file, $ctx);
        } elseif ($name === 'routes' && $callback instanceof ArrowFunction) {
            $this->walkExpr($callback->expr, $file, $ctx);
        } else {
            $this->walkProviderMethod($name, $file, $ctx);
        }
    }

    /**
     * The same route read twice (a file the app and its provider both load) is one route. A route read plain
     * once and under a condition once runs whatever the condition says, so it is plain; so is one read under
     * both branches of one `if` and its `else`.
     *
     * @param  list<RouteDefinition>  $routes
     * @return list<RouteDefinition>
     */
    private function unique(array $routes): array
    {
        $groups = [];
        foreach ($routes as $route) {
            $key = implode('#', [$route->id(), $route->name, $route->file, $route->line, json_encode($route->action), implode(',', array_map(static fn (MiddlewareUse $m): string => $m->id.implode(',', $m->parameters), $route->middleware))]);
            $groups[$key][] = [$route, $this->condsOf[$route] ?? []];
        }

        $unique = [];
        foreach ($groups as $items) {
            $items = $this->collapse($items);
            $plain = array_values(array_filter($items, static fn (array $item): bool => $item[1] === []));
            $unique[] = ($plain[0] ?? $items[0])[0];
        }

        return $unique;
    }

    /**
     * Reads of one route under every arm of one `if` chain (`if`, each `elseif`, `else`) with the same outer
     * conditions are one read under what is left of the conditions: one of the arms always runs. A chain with
     * an arm missing is not.
     *
     * @param  list<array{0: RouteDefinition, 1: list<array<string, mixed>>}>  $items
     * @return list<array{0: RouteDefinition, 1: list<array<string, mixed>>}>
     */
    private function collapse(array $items): array
    {
        do {
            $merged = false;
            $chains = [];
            foreach ($items as $i => [, $conds]) {
                $last = $conds === [] ? null : $conds[array_key_last($conds)];
                if ($last !== null && $last['chain'] !== null && in_array($last['branch'], ['if', 'elseif', 'else'], true)) {
                    $chains[serialize([array_slice($conds, 0, -1), $last['chain']])][] = $i;
                }
            }
            foreach ($chains as $indexes) {
                $arms = array_map(static fn (int $i): array => $items[$i][1][array_key_last($items[$i][1])], $indexes);
                $branches = array_column($arms, 'branch');
                $elseifLines = array_unique(array_map(static fn (array $arm): int => $arm['line'], array_filter($arms, static fn (array $arm): bool => $arm['branch'] === 'elseif')));
                if (! in_array('if', $branches, true) || ! in_array('else', $branches, true) || count($elseifLines) !== $arms[0]['elseifs']) {
                    continue;
                }
                $rest = array_slice($items[$indexes[0]][1], 0, -1);
                $first = $indexes[0];
                $items[$first] = [$items[$first][0]->withCondition(...$this->conditionMeta($rest), conditions: $rest), $rest];
                foreach (array_slice($indexes, 1) as $i) {
                    unset($items[$i]);
                }
                $items = array_values($items);
                $merged = true;
                break;
            }
        } while ($merged);

        return $items;
    }

    /**
     * Conditions that hold a condition and its negation can never all be true, so the route under them is not
     * one. Only a condition that gives one answer is told apart this way (`answer()`): anything else is kept,
     * because dropping a reachable route is worse than showing one that is not.
     *
     * @param  list<array<string, mixed>>  $conds
     */
    private function contradictory(array $conds): bool
    {
        $seen = [];
        foreach ($conds as $cond) {
            if (($cond['key'] ?? null) === null) {
                continue;
            }
            $id = $cond['scope']."\0".$cond['key'];
            $seen[$id][$cond['neg'] ? 1 : 0] = true;
            if (count($seen[$id]) === 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * A condition that is the same answer wherever it is read in the source: a function or a static method with
     * no arguments, a `$this->method()` with none, `config()` or `env()` with literal arguments, or
     * `app()->environment('literal')`, optionally negated with `!` or compared (`==`, `===`, `!=`, `!==`) to a
     * literal. Nothing with another `$variable`, and no call that changes (`now()`, `random_int()`). `key` is the
     * whole source text of the positive form, never the shortened display text; `neg` is whether the condition
     * is its negation; `scope` is the file when the condition uses `$this`.
     *
     * @return array{key: string, neg: bool, scope: string}|null
     */
    private function answer(Expr $condition, string $file): ?array
    {
        $neg = false;
        while ($condition instanceof Expr\BooleanNot) {
            $condition = $condition->expr;
            $neg = ! $neg;
        }

        $positive = $condition;
        $core = $condition;
        if ($condition instanceof Expr\BinaryOp\Identical || $condition instanceof Expr\BinaryOp\NotIdentical || $condition instanceof Expr\BinaryOp\Equal || $condition instanceof Expr\BinaryOp\NotEqual) {
            if ($condition instanceof Expr\BinaryOp\NotIdentical || $condition instanceof Expr\BinaryOp\NotEqual) {
                $neg = ! $neg;
            }
            if ($this->literalValue($condition->right)) {
                $core = $condition->left;
            } elseif ($this->literalValue($condition->left)) {
                $core = $condition->right;
            } else {
                return null;
            }
        }

        $uses = $this->oneAnswerCall($core);
        if ($uses === null) {
            return null;
        }
        $key = $this->printed($positive, $file, false);
        if ($positive !== $core) {
            // `a !== b` and `a === b` are one condition and its negation.
            $key = preg_replace('/\s*(?:!==|===)\s*/', ' === ', $key) ?? $key;
            $key = preg_replace('/\s*(?:!=|==)\s*/', ' == ', $key) ?? $key;
        }
        if (preg_match(self::CHANGING_CALL, $key) === 1) {
            return null;
        }

        return ['key' => $key, 'neg' => $neg, 'scope' => $uses ? $file : ''];
    }

    /** A literal: a string, a number, `true`, `false` or `null`. */
    private function literalValue(Expr $expr): bool
    {
        if ($expr instanceof Expr\ConstFetch) {
            return in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true);
        }

        return $expr instanceof Node\Scalar && ! $expr instanceof Node\Scalar\MagicConst && ! str_contains($expr::class, 'Encaps') && ! str_contains($expr::class, 'Interpolated');
    }

    /** @param  array<Arg|Node\VariadicPlaceholder>  $args */
    private function literalArgs(array $args): bool
    {
        foreach ($args as $arg) {
            if (! $arg instanceof Arg || $arg->unpack || ! $this->literalValue($arg->value)) {
                return false;
            }
        }

        return true;
    }

    /** @return bool|null whether it uses `$this`; null when it is not a one-answer call */
    private function oneAnswerCall(Expr $expr): ?bool
    {
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $name = strtolower($expr->name->toString());
            if ($expr->args === [] || (in_array($name, ['config', 'env'], true) && $this->literalArgs($expr->args))) {
                return false;
            }

            return null;
        }
        if ($expr instanceof StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier && $expr->args === []) {
            return false;
        }
        if ($expr instanceof MethodCall && $expr->name instanceof Node\Identifier) {
            if ($expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->args === []) {
                return true;
            }
            if ($expr->var instanceof Expr\FuncCall && $expr->var->name instanceof Node\Name && strtolower($expr->var->name->toString()) === 'app'
                && $expr->var->args === [] && $expr->name->toString() === 'environment' && $this->literalArgs($expr->args)) {
                return false;
            }
        }

        return null;
    }

    /**
     * What `meta.condition` and friends say for these conditions: outermost first, three at most, the branch of
     * the last one joined, the `if` that guards the route, and what they ask about.
     *
     * @param  list<array<string, mixed>>  $all
     * @return array{0: ?string, 1: ?string, 2: ?array{file: string, line: int}, 3: ?string}
     */
    private function conditionMeta(array $all): array
    {
        $conds = array_slice($all, 0, self::MAX_CONDITIONS);
        if ($conds === []) {
            return [null, null, null, null];
        }

        return [
            implode(' && ', array_column($conds, 'text')),
            $conds[array_key_last($conds)]['branch'],
            ['file' => $conds[0]['file'], 'line' => $conds[0]['line']],
            ConditionKind::strongest(...array_column($conds, 'kind')),
        ];
    }

    // ---------------------------------------------------------------- walking

    /** @param  array<string, mixed>  $ctx */
    private function walkFile(string $file, array $ctx): void
    {
        if (in_array($file, $this->visiting, true)) {
            return;
        }
        $this->visiting[] = $file;
        $this->filesWalked++;
        $this->scoped(fn () => $this->walk(PhpParserFactory::parse($this->files->read($file))->stmts, $file, $ctx));
        array_pop($this->visiting);
    }

    /**
     * @param  array<Node>  $stmts
     * @param  array<string, mixed>  $ctx
     */
    private function walk(array $stmts, string $file, array $ctx): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Expression) {
                $this->walkExpr($stmt->expr, $file, $ctx);
            } elseif ($stmt instanceof Stmt\ClassLike || $stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\ClassMethod) {
                continue;
            } elseif ($stmt instanceof Stmt\If_) {
                $this->walkIf($stmt, $file, $ctx);
            } elseif ($stmt instanceof Stmt && ($loop = $this->loopCondition($stmt, $file)) !== null) {
                $this->branch++;
                $this->walk($stmt->stmts, $file, $this->withCondition($ctx, $loop));
                $this->branch--;
            } elseif ($stmt instanceof Stmt) {
                $this->branch++;
                foreach ($stmt->getSubNodeNames() as $name) {
                    $value = $stmt->{$name};
                    if (is_array($value)) {
                        $this->walk(array_filter($value, static fn ($v): bool => $v instanceof Stmt), $file, $ctx);
                    } elseif ($value instanceof Stmt) {
                        $this->walk([$value], $file, $ctx);
                    }
                }
                $this->branch--;
            }
        }
    }

    /**
     * `if`, `elseif` and `else` each read their statements under the condition that picks them. `else`
     * carries the condition of its `if` (the one that was false), as written.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function walkIf(Stmt\If_ $if, string $file, array $ctx): void
    {
        $this->branch++;
        $line = $if->getStartLine();
        $elseifs = count($if->elseifs);
        $chain = $file.':'.$if->getStartFilePos();
        // Each arm starts from the variables as they were before the `if`: an assignment in one arm is not seen by the next.
        $before = $this->variables;
        $arms = [];
        $this->walk($if->stmts, $file, $this->withCondition($ctx, $this->conditionEntry($if->cond, 'if', $file, $line, null, $elseifs, $chain)));
        $arms[] = $this->variables;
        foreach ($if->elseifs as $elseif) {
            $this->variables = $before;
            $this->walk($elseif->stmts, $file, $this->withCondition($ctx, $this->conditionEntry($elseif->cond, 'elseif', $file, $elseif->getStartLine(), null, $elseifs, $chain)));
            $arms[] = $this->variables;
        }
        if ($if->else !== null) {
            $this->variables = $before;
            $this->walk($if->else->stmts, $file, $this->withCondition($ctx, $this->conditionEntry($if->cond, 'else', $file, $line, null, $elseifs, $chain)));
            $arms[] = $this->variables;
        }
        $this->variables = $this->mergeArms($before, $arms);
        $this->branch--;
    }

    /**
     * What a variable holds after an `if`: the chains of every arm that assigned it (each of those arms also holds
     * the chain from before the `if`, marked `after-if`); a variable no arm assigned is as it was.
     *
     * @param  array<string, list<array<string, mixed>>>  $before
     * @param  list<array<string, list<array<string, mixed>>>>  $arms
     * @return array<string, list<array<string, mixed>>>
     */
    private function mergeArms(array $before, array $arms): array
    {
        $merged = $before;
        foreach (array_unique(array_merge(...array_map('array_keys', $arms))) as $name) {
            $changed = [];
            foreach ($arms as $arm) {
                if (($arm[$name] ?? null) !== ($before[$name] ?? null)) {
                    foreach ($arm[$name] ?? [] as $chain) {
                        $changed[serialize($chain)] = $chain;
                    }
                }
            }
            if ($changed !== []) {
                $merged[$name] = array_values($changed);
            }
        }

        return $merged;
    }

    /** @return array{text: string, branch: string, file: string, line: int, kind: string}|null */
    private function loopCondition(Stmt $stmt, string $file): ?array
    {
        $line = $stmt->getStartLine();

        return match (true) {
            $stmt instanceof Stmt\Foreach_ => $this->conditionEntry($stmt->expr, 'loop', $file, $line, 'foreach ('.$this->printed($stmt->expr, $file).' as ...)'),
            $stmt instanceof Stmt\While_, $stmt instanceof Stmt\Do_ => $this->conditionEntry($stmt->cond, 'loop', $file, $line, 'while ('.$this->printed($stmt->cond, $file).')'),
            $stmt instanceof Stmt\For_ => ['text' => 'for (...)', 'branch' => 'loop', 'elseifs' => 0, 'chain' => "{$file}:{$line}", 'file' => $file, 'line' => $line, 'kind' => ConditionKind::OTHER, 'key' => null, 'neg' => false, 'scope' => ''],
            default => null,
        };
    }

    /** @return array{text: string, branch: string, elseifs: int, file: string, line: int, kind: string} */
    private function conditionEntry(Expr $condition, string $branch, string $file, int $line, ?string $text = null, int $elseifs = 0, ?string $chain = null): array
    {
        return [
            // An `else` is the `if` condition false: written `! (cond)`, so nothing reads it the wrong way round.
            'text' => $text ?? ($branch === 'else' ? $this->negated($this->printed($condition, $file)) : $this->printed($condition, $file)),
            'branch' => $branch,
            'elseifs' => $elseifs,
            // The `if` (or ternary) every arm of one chain shares, by position: its arms are told apart from another `if` on the line.
            'chain' => $chain ?? "{$file}:{$line}",
            'file' => $file,
            'line' => $line,
            'kind' => ConditionKind::of($condition, fn (string $name): ?Expr => $this->helperReturn($name)),
            // What tells it from its negation when nothing is evaluated: see `answer()`. A loop has none.
            ...($text === null ? $this->answerFields($condition, $branch, $file) : ['key' => null, 'neg' => false, 'scope' => '']),
        ];
    }

    /** @return array{key: ?string, neg: bool, scope: string} */
    private function answerFields(Expr $condition, string $branch, string $file): array
    {
        $answer = $this->answer($condition, $file);
        if ($answer === null) {
            return ['key' => null, 'neg' => false, 'scope' => ''];
        }

        return ['key' => $answer['key'], 'neg' => $branch === 'else' ? ! $answer['neg'] : $answer['neg'], 'scope' => $answer['scope']];
    }

    /** `! (cond)`; a condition that is already `! (x)` gives back `x`. */
    private function negated(string $text): string
    {
        if (preg_match('/^! \((.*)\)$/', $text, $m) === 1 && $this->balanced($m[1])) {
            return $m[1];
        }

        return "! ({$text})";
    }

    private function balanced(string $text): bool
    {
        $depth = 0;
        foreach (str_split($text) as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /** The condition as the source says it, on one line (names are not resolved to `\\app()`). */
    private function printed(Expr $expr, string $file, bool $shorten = true): string
    {
        $start = $expr->getStartFilePos();
        $end = $expr->getEndFilePos();
        $text = $start >= 0 && $end >= $start
            ? substr($this->files->read($file), $start, $end - $start + 1)
            : (new Standard)->prettyPrintExpr($expr);
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return $shorten && mb_strlen($text) > 200 ? mb_substr($text, 0, 197).'...' : $text;
    }

    /** The one expression a helper function of the app returns, when its whole body is a single `return`. */
    private function helperReturn(string $name): ?Expr
    {
        $function = ($this->appFunctions ??= AppFunctions::of($this->files))->find($name);
        if ($function === null) {
            return null;
        }
        $stmts = array_values(array_filter($function['node']->stmts, static fn ($s): bool => ! $s instanceof Stmt\Nop));

        return count($stmts) === 1 && $stmts[0] instanceof Stmt\Return_ ? $stmts[0]->expr : null;
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array{text: string, branch: string, file: string, line: int, kind: string}  $entry
     * @return array<string, mixed>
     */
    private function withCondition(array $ctx, array $entry): array
    {
        $ctx['conds'][] = $entry;

        return $ctx;
    }

    /**
     * A context that came from a variable also runs under the conditions of the code that uses it.
     *
     * @param  array<string, mixed>  $start
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function mergeConditions(array $start, array $ctx): array
    {
        foreach ($ctx['conds'] as $entry) {
            $known = array_filter($start['conds'], static fn (array $c): bool => $c['file'] === $entry['file'] && $c['line'] === $entry['line'] && $c['branch'] === $entry['branch']);
            if ($known === []) {
                $start['conds'][] = $entry;
            }
        }

        return $start;
    }

    /** Runs a walk with its own variables: a method, a file or a callback does not see the caller's. */
    private function scoped(callable $walk): void
    {
        [$variables, $branch] = [$this->variables, $this->branch];
        [$this->variables, $this->branch] = [[], 0];
        $walk();
        [$this->variables, $this->branch] = [$variables, $branch];
    }

    /** @param  array<string, mixed>  $ctx */
    private function walkExpr(Expr $expr, string $file, array $ctx): void
    {
        if ($expr instanceof Expr\Include_) {
            $this->include($expr->expr, $file, $ctx);

            return;
        }
        if ($expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
            $this->assign($expr->var->name, $expr->expr, $file, $ctx);

            return;
        }
        if ($expr instanceof Expr\Ternary) {
            if ($expr->if !== null) {
                $this->walkExpr($expr->if, $file, $this->withCondition($ctx, $this->conditionEntry($expr->cond, 'if', $file, $expr->getStartLine(), null, 0, $file.':'.$expr->getStartFilePos())));
            }
            $this->walkExpr($expr->else, $file, $this->withCondition($ctx, $this->conditionEntry($expr->cond, 'else', $file, $expr->getStartLine(), null, 0, $file.':'.$expr->getStartFilePos())));

            return;
        }
        if ($expr instanceof MethodCall && $this->providerMethods !== [] && $expr->var instanceof Expr\Variable
            && $expr->var->name === 'this' && $expr->name instanceof Node\Identifier) {
            $this->providerCall($expr, $file, $ctx);

            return;
        }
        if ($expr instanceof MethodCall || $expr instanceof StaticCall) {
            $this->chain($expr, $file, $ctx);
        }
    }

    /** @param  array<string, mixed>  $ctx */
    private function include(Expr $path, string $file, array $ctx): void
    {
        $target = $this->evalPath($path, $file);
        if ($target !== null && in_array($target, $this->files->routes(), true)) {
            $this->walkFile($target, $ctx);
        }
    }

    // ----------------------------------------------------------------- chains

    /** @param  array<string, mixed>  $ctx */
    private function chain(Expr $expr, string $file, array $ctx): void
    {
        $resolved = $this->resolveChain($expr, $ctx);
        if ($resolved === null) {
            return;
        }

        // A chain that starts at a variable continues every context the variable may hold.
        foreach ($resolved[0] as $start) {
            $this->chainFrom($resolved[1], $file, $this->mergeConditions($start, $ctx));
        }
    }

    /**
     * @param  list<array{name: string, args: list<Arg>, line: int}>  $calls  root call first
     * @param  array<string, mixed>  $ctx
     */
    private function chainFrom(array $calls, string $file, array $ctx): void
    {
        $terminal = null;
        foreach ($calls as $i => $call) {
            if (in_array($call['name'], [...self::REGISTER, ...self::OTHER_TERMINALS], true)) {
                $terminal = $i;
                break;
            }
        }
        if ($terminal === null) {
            return;
        }

        $groupName = $ctx['name'];
        foreach ($calls as $i => $call) {
            if ($i !== $terminal) {
                $ctx = $this->applyAttribute($ctx, $call['name'], $call['args'], $file, $call['line']);
            }
        }

        $this->terminalPos = $calls[$terminal]['pos'] ?? null;

        // A route is only named when this chain names it; a bare group prefix (`admin.`) is not a name.
        $ctx['ownName'] = $ctx['name'] !== $groupName;
        $call = $calls[$terminal];
        match (true) {
            $call['name'] === 'group' => $this->group($call['args'], $file, $ctx),
            $call['name'] === 'resource' => $this->resource($call, $calls, $terminal, $file, $ctx, false),
            $call['name'] === 'apiResource' => $this->resource($call, $calls, $terminal, $file, $ctx, true),
            $call['name'] === 'resources' => $this->resources($call, $calls, $terminal, $file, $ctx, false),
            $call['name'] === 'apiResources' => $this->resources($call, $calls, $terminal, $file, $ctx, true),
            $call['name'] === 'singleton' => $this->singleton($call, $calls, $terminal, $file, $ctx, false),
            $call['name'] === 'apiSingleton' => $this->singleton($call, $calls, $terminal, $file, $ctx, true),
            $call['name'] === 'view' => $this->view($call, $file, $ctx),
            $call['name'] === 'inertia' => $this->inertia($call, $file, $ctx),
            in_array($call['name'], ['redirect', 'permanentRedirect'], true) => $this->redirect($call, $file, $ctx),
            default => $this->register($call, $file, $ctx),
        };
    }

    /**
     * The calls of a chain and the contexts it starts from: `Route::...` starts from the context of the
     * code around it, `$variable->...` from the contexts the variable holds.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{0: list<array<string, mixed>>, 1: list<array{name: string, args: list<Arg>, line: int}>}|null
     */
    private function resolveChain(Expr $expr, array $ctx): ?array
    {
        $calls = $this->flatten($expr);
        if ($calls !== null) {
            return [[$ctx], $calls];
        }

        $rest = [];
        while ($expr instanceof MethodCall && $expr->name instanceof Node\Identifier) {
            array_unshift($rest, ['name' => $expr->name->toString(), 'args' => $this->args($expr->args), 'line' => $expr->name->getStartLine(), 'pos' => $expr->name->getStartFilePos()]);
            $expr = $expr->var;
        }
        if ($rest !== [] && $expr instanceof Expr\Variable && is_string($expr->name) && isset($this->variables[$expr->name])) {
            return [$this->variables[$expr->name], $rest];
        }

        return null;
    }

    /**
     * `$admin = Route::middleware('admin')->prefix($prefix);` keeps the group's attributes in a variable that a
     * later `$admin->group(...)` uses. Inside an `if` the variable may or may not be assigned again, so it then
     * holds both; a chain that does anything else than set attributes is not kept.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function assign(string $name, Expr $value, string $file, array $ctx): void
    {
        $resolved = $value instanceof MethodCall || $value instanceof StaticCall ? $this->resolveChain($value, $ctx) : null;

        if ($resolved !== null && array_diff(array_column($resolved[1], 'name'), self::ATTRIBUTES) === []) {
            $contexts = [];
            foreach ($resolved[0] as $start) {
                foreach ($resolved[1] as $call) {
                    $start = $this->applyAttribute($start, $call['name'], $call['args'], $file, $call['line']);
                }
                $contexts[] = $this->mergeConditions($start, $ctx);
            }
            $this->variables[$name] = $this->branch > 0 ? [...$this->afterIf($this->variables[$name] ?? [], $ctx), ...$contexts] : $contexts;
        } elseif ($this->branch === 0) {
            unset($this->variables[$name]);
        }
    }

    /**
     * The chains a variable held before an `if` assigned it again are read after that `if` too: they are the
     * ones that run when the condition is false. Marked `after-if` with the condition that decided.
     *
     * @param  list<array<string, mixed>>  $held
     * @param  array<string, mixed>  $ctx
     * @return list<array<string, mixed>>
     */
    private function afterIf(array $held, array $ctx): array
    {
        if ($ctx['conds'] === []) {
            return $held;
        }
        foreach ($held as $i => $start) {
            if ($start['conds'] === [] || $this->startsWith($ctx['conds'], $start['conds'])) {
                $held[$i]['conds'] = $ctx['conds'];
                $last = array_key_last($ctx['conds']);
                $loop = $ctx['conds'][$last]['branch'] === 'loop';
                $held[$i]['conds'][$last]['branch'] = $loop ? 'after-loop' : 'after-if';
                // What ran instead of the branch that assigned: the condition false (an `else` entry already is).
                // A loop header is not a condition: it stays as written.
                if (! $loop) {
                    $held[$i]['conds'][$last]['text'] = $this->negated($ctx['conds'][$last]['text']);
                    $held[$i]['conds'][$last]['neg'] = ! ($ctx['conds'][$last]['neg'] ?? false);
                }
                $held[$i]['conds'][$last]['chain'] = null;
            }
        }

        return $held;
    }

    /**
     * Whether `$held` is the first conditions of `$conds` and fewer: a chain made under the outer conditions only,
     * before the `if` that assigned the variable again.
     *
     * @param  list<array<string, mixed>>  $conds
     * @param  list<array<string, mixed>>  $held
     */
    private function startsWith(array $conds, array $held): bool
    {
        if (count($held) >= count($conds)) {
            return false;
        }
        foreach ($held as $i => $entry) {
            foreach (['file', 'line', 'branch', 'text'] as $key) {
                if (($conds[$i][$key] ?? null) !== $entry[$key]) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<array{name: string, args: list<Arg>, line: int}>|null root call first */
    private function flatten(Expr $expr): ?array
    {
        $calls = [];
        while ($expr instanceof MethodCall) {
            if ($expr->name instanceof Node\Identifier) {
                array_unshift($calls, ['name' => $expr->name->toString(), 'args' => $this->args($expr->args), 'line' => $expr->name->getStartLine(), 'pos' => $expr->name->getStartFilePos()]);
            } else {
                return null;
            }
            $expr = $expr->var;
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier
            && in_array($expr->class->getLast(), ['Route', 'Router'], true)) {
            array_unshift($calls, ['name' => $expr->name->toString(), 'args' => $this->args($expr->args), 'line' => $expr->name->getStartLine(), 'pos' => $expr->name->getStartFilePos()]);

            return $calls;
        }

        // `$router->get(...)`: the first method call is the root.
        if ($expr instanceof Expr\Variable && $expr->name === 'router' && $calls !== []) {
            return $calls;
        }

        return null;
    }

    /** @param  array<Arg|Node\VariadicPlaceholder>  $args @return list<Arg> */
    private function args(array $args): array
    {
        return array_values(array_filter($args, static fn ($a): bool => $a instanceof Arg));
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  list<Arg>  $args
     * @return array<string, mixed>
     */
    private function applyAttribute(array $ctx, string $name, array $args, string $file, int $line): array
    {
        $first = $args[0]->value ?? null;

        // `domain(null)` and `prefix(null)` set nothing: absent, not unreadable.
        if (in_array($name, ['prefix', 'domain'], true) && $first instanceof Expr\ConstFetch && $first->name->toLowerString() === 'null') {
            return $ctx;
        }

        switch ($name) {
            case 'prefix':
                if ($first === null) {
                    break;
                }
                $literal = $this->literal($first);
                $segment = $literal;
                if ($literal === null) {
                    // Never drop it: the route would sit at a URI it does not have (ADR 0034).
                    $source = $this->sourceOf($first);
                    $ctx['prefixSource'] ??= $source;
                    $segment = RouteDefinition::unreadableSegment($source);
                }
                $ctx['prefix'] = $this->join($ctx['prefix'], $segment);
                break;
            case 'name':
            case 'as':
                $ctx['name'] .= $this->literal($first) ?? '';
                break;
            case 'domain':
                // A domain that is not a literal replaces the parent's, spelled as the source says it.
                [$ctx['domain'], $ctx['domainSource']] = $this->domainOf($first) ?? [$ctx['domain'], $ctx['domainSource']];
                break;
            case 'namespace':
                $ctx['namespace'] = $this->literal($first) ?? $ctx['namespace'];
                break;
            case 'controller':
                $ctx['controller'] = $this->literal($first) ?? $ctx['controller'];
                break;
            case 'middleware':
                foreach ($this->middlewareUses($args, $file, $line) as $use) {
                    $ctx['middleware'][] = $use;
                }
                break;
            case 'withoutMiddleware':
                foreach ($this->middlewareUses($args, $file, $line) as $use) {
                    $ctx['without'][] = $use->id;
                }
                break;
        }

        return $ctx;
    }

    /** @param  array<string, mixed>  $ctx @return array<string, mixed> */
    private function applyArray(array $ctx, Expr $attributes, string $file): array
    {
        if (! $attributes instanceof Expr\Array_) {
            return $ctx;
        }
        foreach ($attributes->items as $item) {
            $key = $item->key instanceof String_ ? $item->key->value : null;
            $name = match ($key) {
                'prefix' => 'prefix', 'as' => 'name', 'domain' => 'domain', 'namespace' => 'namespace',
                'controller' => 'controller', 'middleware' => 'middleware', 'excluded_middleware' => 'withoutMiddleware',
                default => null,
            };
            if ($name !== null) {
                $ctx = $this->applyAttribute($ctx, $name, [new Arg($item->value)], $file, $item->getStartLine());
            }
        }

        return $ctx;
    }

    /** @param  list<Arg>  $args @param  array<string, mixed>  $ctx */
    private function group(array $args, string $file, array $ctx): void
    {
        $body = null;
        foreach ($args as $arg) {
            if ($arg->value instanceof Expr\Array_ && count($args) > 1) {
                $ctx = $this->applyArray($ctx, $arg->value, $file);
            } else {
                $body = $arg->value;
            }
        }

        if ($body instanceof Closure) {
            $this->walkClosure($body, $file, $ctx);
        } elseif ($body instanceof ArrowFunction) {
            $this->walkExpr($body->expr, $file, $ctx);
        } elseif ($body !== null) {
            $this->include($body, $file, $ctx);
        }
    }

    // -------------------------------------------------------------- one route

    /** @param  array{name: string, args: list<Arg>, line: int}  $call @param  array<string, mixed>  $ctx */
    private function register(array $call, string $file, array $ctx): void
    {
        $args = $call['args'];
        $name = $call['name'];

        if ($name === 'match') {
            $verbs = $this->literalList($args[0]->value ?? null);
            [$uriArg, $actionArg] = [$args[1] ?? null, $args[2] ?? null];
        } else {
            $verbs = $name === 'any' ? $this->anyVerbs() : [strtoupper($name)];
            [$uriArg, $actionArg] = [$args[0] ?? null, $args[1] ?? null];
        }

        $uri = $uriArg === null ? null : $this->literal($uriArg->value);
        if ($uri === null || $verbs === []) {
            return; // dynamic URI or verbs: cannot be read statically
        }

        $action = $this->action($actionArg?->value, $ctx, $file);
        $this->routes[] = $this->definition($verbs, $this->join($ctx['prefix'], $uri), $this->ownName($ctx), $ctx, $action, $file, $call['line']);
    }

    /** `Route::view($uri, $view, $data = [])`: a GET route that renders a view, no controller. */
    private function view(array $call, string $file, array $ctx): void
    {
        $uri = $this->literal($call['args'][0]->value ?? null);
        if ($uri === null) {
            return;
        }
        $view = $this->literal($call['args'][1]->value ?? null);
        $action = $view === null ? RouteAction::unresolved() : RouteAction::view($view);

        $this->routes[] = $this->definition(['GET'], $this->join($ctx['prefix'], $uri), $this->ownName($ctx), $ctx, $action, $file, $call['line']);
    }

    /** `Route::inertia($uri, $component, $props = [])`: a GET route that renders an Inertia page, no controller. */
    private function inertia(array $call, string $file, array $ctx): void
    {
        $uri = $this->literal($call['args'][0]->value ?? null);
        if ($uri === null) {
            return;
        }
        $component = $this->literal($call['args'][1]->value ?? null);
        $action = $component === null || $component === ''
            ? RouteAction::unresolved()
            : RouteAction::inertia($component, PropReader::read($call['args'][2] ?? null));

        $this->routes[] = $this->definition(['GET'], $this->join($ctx['prefix'], $uri), $this->ownName($ctx), $ctx, $action, $file, $call['line']);
    }

    /** `Route::redirect($uri, $destination, $status = 302)` and `permanentRedirect` (301): registered for every verb. */
    private function redirect(array $call, string $file, array $ctx): void
    {
        $uri = $this->literal($call['args'][0]->value ?? null);
        if ($uri === null) {
            return;
        }
        $destination = $this->literal($call['args'][1]->value ?? null);
        $statusArg = $call['args'][2]->value ?? null;
        $status = $statusArg instanceof Node\Scalar\Int_ ? $statusArg->value : ($call['name'] === 'permanentRedirect' ? 301 : 302);
        $action = $destination === null ? RouteAction::unresolved() : RouteAction::redirect($destination, $status);

        $this->routes[] = $this->definition($this->anyVerbs(), $this->join($ctx['prefix'], $uri), $this->ownName($ctx), $ctx, $action, $file, $call['line']);
    }

    /** A route is only named when its own chain names it; a bare group prefix (`admin.`) is not a name. */
    private function ownName(array $ctx): ?string
    {
        return ($ctx['ownName'] ?? false) ? $ctx['name'] : null;
    }

    /** @param  array<string, mixed>  $ctx */
    private function action(?Expr $expr, array $ctx, string $file): RouteAction
    {
        if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
            return RouteAction::closure($file, $expr->getStartLine());
        }

        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name) {
            return RouteAction::controller($expr->class->toString(), '__invoke');
        }

        if ($expr instanceof Expr\Array_ && count($expr->items) === 2) {
            $class = $expr->items[0]->value;
            $method = $expr->items[1]->value;
            if ($class instanceof Expr\ClassConstFetch && $class->class instanceof Node\Name && $method instanceof String_) {
                return RouteAction::controller($class->class->toString(), $method->value);
            }

            return RouteAction::unresolved();
        }

        if ($expr instanceof String_) {
            $value = $expr->value;
            if (! str_contains($value, '@')) {
                if ($ctx['controller'] !== null) {
                    return RouteAction::controller($ctx['controller'], $value);
                }
                [$class, $method] = [$value, '__invoke'];
            } else {
                [$class, $method] = explode('@', $value, 2);
            }

            return $this->qualify($class, $method, $ctx);
        }

        return RouteAction::unresolved();
    }

    /** `'HomeController@index'` strings: Laravel prepends the group namespace; with none set the App default is assumed (inferred). */
    private function qualify(string $class, string $method, array $ctx): RouteAction
    {
        if (str_starts_with($class, '\\')) {
            return RouteAction::controller($class, $method);
        }
        if ($ctx['namespace'] !== null) {
            return RouteAction::controller(trim($ctx['namespace'], '\\').'\\'.$class, $method);
        }
        if (str_contains($class, '\\')) {
            return RouteAction::controller($class, $method);
        }

        return RouteAction::controller('App\\Http\\Controllers\\'.$class, $method, inferred: true);
    }

    // -------------------------------------------------------------- resources

    /**
     * Options from the chained calls (`->only()`, `->names()`, `->creatable()` ...) and,
     * for `resources()` / `apiResources()`, from the optional second array argument.
     *
     * @param  list<array{name: string, args: list<Arg>, line: int}>  $calls
     * @return array{only: ?list<string>, except: ?list<string>, names: array<string, string>|string|null, parameters: array<string, string>, creatable: bool, destroyable: bool}
     */
    private function options(array $calls, int $terminal, ?Expr $extra = null): array
    {
        $options = ['only' => null, 'except' => null, 'names' => null, 'parameters' => [], 'creatable' => false, 'destroyable' => false];

        if ($extra instanceof Expr\Array_) {
            foreach ($extra->items as $item) {
                $this->setOption($options, $this->literal($item->key), $item->value, [new Arg($item->value)]);
            }
        }
        foreach ($calls as $i => $other) {
            if ($i !== $terminal) {
                $this->setOption($options, $other['name'], $other['args'][0]->value ?? null, $other['args']);
            }
        }

        return $options;
    }

    /** @param  array<string, mixed>  $options @param  list<Arg>  $args */
    private function setOption(array &$options, ?string $name, ?Expr $value, array $args): void
    {
        switch ($name) {
            case 'only':
            case 'except':
                $options[$name] = $this->literalList($value, $args);
                break;
            case 'names':
                $options['names'] = $value instanceof Expr\Array_ ? $this->literalMap($value) : $this->literal($value);
                break;
            case 'parameters':
                if ($value instanceof Expr\Array_) {
                    $options['parameters'] = $this->literalMap($value) + $options['parameters'];
                }
                break;
            case 'parameter':
                $from = $this->literal($value);
                $to = $this->literal($args[1]->value ?? null);
                if ($from !== null && $to !== null) {
                    $options['parameters'][$from] = $to;
                }
                break;
            case 'creatable':
            case 'destroyable':
                $options[$name] = true;
                break;
        }
    }

    private function controllerName(?Expr $expr): ?string
    {
        return $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name
            ? $expr->class->toString()
            : $this->literal($expr);
    }

    /**
     * @param  array{name: string, args: list<Arg>, line: int}  $call
     * @param  list<array{name: string, args: list<Arg>, line: int}>  $calls
     * @param  array<string, mixed>  $ctx
     */
    private function resource(array $call, array $calls, int $terminal, string $file, array $ctx, bool $api): void
    {
        $resource = $this->literal($call['args'][0]->value ?? null);
        $controller = $this->controllerName($call['args'][1]->value ?? null);
        if ($resource !== null && $controller !== null) {
            $this->expandResource($resource, $controller, $this->options($calls, $terminal), $api, $file, $call['line'], $ctx);
        }
    }

    /** `Route::resources([...])` / `apiResources([...])`: every entry is a resource, all defined on the call line. */
    private function resources(array $call, array $calls, int $terminal, string $file, array $ctx, bool $api): void
    {
        $map = $call['args'][0]->value ?? null;
        if (! $map instanceof Expr\Array_) {
            return;
        }
        $options = $this->options($calls, $terminal, $call['args'][1]->value ?? null);

        foreach ($map->items as $item) {
            $resource = $this->literal($item->key);
            $controller = $this->controllerName($item->value);
            if ($resource !== null && $controller !== null) {
                $this->expandResource($resource, $controller, $options, $api, $file, $call['line'], $ctx);
            }
        }
    }

    /** `Route::singleton()` / `apiSingleton()`: one instance, no wildcard; `->creatable()` / `->destroyable()` add verbs. */
    private function singleton(array $call, array $calls, int $terminal, string $file, array $ctx, bool $api): void
    {
        $resource = $this->literal($call['args'][0]->value ?? null);
        $controller = $this->controllerName($call['args'][1]->value ?? null);
        if ($resource === null || $controller === null) {
            return;
        }
        $options = $this->options($calls, $terminal);

        $active = $api ? ['show', 'update'] : ['show', 'edit', 'update'];
        if ($options['creatable']) {
            array_push($active, ...($api ? ['store', 'destroy'] : ['create', 'store', 'destroy']));
        }
        if ($options['destroyable']) {
            $active[] = 'destroy';
        }

        [$base] = $this->resourceBase($resource, $options['parameters']);
        foreach (self::SINGLETON_VERBS as $verb => [$methods, $suffix]) {
            if (! in_array($verb, $active, true) || ! $this->wanted($verb, $options)) {
                continue;
            }
            $this->routes[] = $this->definition(
                $methods, $this->join($ctx['prefix'], $base.$suffix), $ctx['name'].$this->resourceName($resource, $verb, $options),
                $ctx, RouteAction::controller($controller, $verb), $file, $call['line'],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $ctx
     */
    private function expandResource(string $resource, string $controller, array $options, bool $api, string $file, int $line, array $ctx): void
    {
        [$base, $wildcard] = $this->resourceBase($resource, $options['parameters']);

        foreach (self::RESOURCE_VERBS as $verb => [$methods, $suffix]) {
            if (($api && in_array($verb, ['create', 'edit'], true)) || ! $this->wanted($verb, $options)) {
                continue;
            }
            $this->routes[] = $this->definition(
                $methods, $this->join($ctx['prefix'], $base.str_replace('{p}', $wildcard, $suffix)),
                $ctx['name'].$this->resourceName($resource, $verb, $options),
                $ctx, RouteAction::controller($controller, $verb), $file, $line,
            );
        }
    }

    /** @param  array<string, mixed>  $options */
    private function wanted(string $verb, array $options): bool
    {
        return ($options['only'] === null || in_array($verb, $options['only'], true))
            && ($options['except'] === null || ! in_array($verb, $options['except'], true));
    }

    /** @param  array<string, mixed>  $options */
    private function resourceName(string $resource, string $verb, array $options): string
    {
        $names = $options['names'];

        return (is_array($names) ? ($names[$verb] ?? null) : null)
            ?? (is_string($names) ? $names : $resource).'.'.$verb;
    }

    /**
     * `photos.comments` => `photos/{photo}/comments`, plus the wildcard of the last segment.
     *
     * @param  array<string, string>  $parameters
     * @return array{0: string, 1: string}
     */
    private function resourceBase(string $resource, array $parameters): array
    {
        $segments = explode('.', trim($resource, '/'));
        $base = '';
        foreach ($segments as $i => $segment) {
            $base .= ($i > 0 ? '/' : '').$segment;
            if ($i < count($segments) - 1) {
                $base .= '/{'.$this->wildcard($segment, $parameters).'}';
            }
        }

        return [$base, '{'.$this->wildcard(end($segments), $parameters).'}'];
    }

    /** @param  array<string, string>|null  $parameters */
    private function wildcard(string $segment, ?array $parameters): string
    {
        return $parameters[$segment] ?? str_replace('-', '_', Str::singular($segment));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Which verbs `Route::any()` registers depends on the Laravel version (newer releases add
     * `QUERY`), and it is part of the route id. Taken from the caller, else from the installed
     * framework's `Router::$verbs` (parsed, never loaded), else the classic seven.
     *
     * @return list<string>
     */
    private function anyVerbs(): array
    {
        if ($this->anyVerbs !== null) {
            return $this->anyVerbs;
        }
        if ($this->resolvedAnyVerbs !== null) {
            return $this->resolvedAnyVerbs;
        }

        $verbs = [];
        $router = 'vendor/laravel/framework/src/Illuminate/Routing/Router.php';
        if (is_file($this->files->path($router))) {
            $property = (new NodeFinder)->findFirst(
                PhpParserFactory::parse($this->files->read($router))->stmts,
                static fn (Node $n): bool => $n instanceof Node\PropertyItem && $n->name->toString() === 'verbs' && $n->default instanceof Expr\Array_,
            );
            if ($property instanceof Node\PropertyItem) {
                foreach ($property->default->items as $item) {
                    if ($item->value instanceof String_) {
                        $verbs[] = $item->value->value;
                    }
                }
            }
        }

        return $this->resolvedAnyVerbs = $verbs !== [] ? $verbs : self::ANY_VERBS;
    }

    /**
     * @param  list<string>  $methods
     * @param  array<string, mixed>  $ctx
     */
    private function definition(array $methods, string $uri, ?string $name, array $ctx, RouteAction $action, string $file, int $line): RouteDefinition
    {
        $seen = [];
        $middleware = [];
        foreach ($ctx['middleware'] as $use) {
            if (in_array($use->id, $ctx['without'], true) || isset($seen[$use->id])) {
                continue;
            }
            $seen[$use->id] = true;
            $middleware[] = $use;
        }

        // Never a value of the condition (ADR 0034, amendment).
        [$condition, $branch, $site, $kind] = $this->conditionMeta($ctx['conds']);

        $definition = new RouteDefinition(
            $methods, $uri, $ctx['domain'], $name, $action, $middleware, $file, $line, $this->lineOf($file, $line),
            domainSource: $ctx['domain'] === null ? null : $ctx['domainSource'],
            prefixSource: $ctx['prefixSource'],
            uriUnreadable: $ctx['prefixSource'] !== null,
            condition: $condition, branch: $branch, conditionSite: $site, conditionKind: $kind, definedAt: $this->terminalPos, conditions: $ctx['conds'],
        );
        $this->condsOf[$definition] = $ctx['conds'];

        return $definition;
    }

    /**
     * @param  list<MiddlewareUse>  $middleware
     * @return array<string, mixed>
     */
    private function context(string $prefix = '', array $middleware = [], ?string $prefixSource = null): array
    {
        return ['prefix' => $prefix, 'prefixSource' => $prefixSource, 'name' => '', 'domain' => null, 'domainSource' => null, 'namespace' => null, 'controller' => null, 'middleware' => $middleware, 'without' => [], 'conds' => []];
    }

    /** @param  list<Arg>  $args @return list<MiddlewareUse> */
    private function middlewareUses(array $args, string $file, int $line): array
    {
        $uses = [];
        $snippet = $this->lineOf($file, $line);
        foreach ($args as $arg) {
            foreach ($this->names($arg->value) as $name) {
                $uses[] = MiddlewareUse::fromName($name, $file, $line, $snippet);
            }
        }

        return $uses;
    }

    /** @return list<string> strings and `X::class` names found in a string, class constant or array of them */
    private function names(Expr $expr): array
    {
        if ($expr instanceof Expr\Array_) {
            return array_merge([], ...array_map(fn ($item) => $this->names($item->value), $expr->items));
        }
        $value = $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name
            ? $expr->class->toString()
            : $this->literal($expr);

        return $value === null ? [] : [$value];
    }

    /**
     * The domain of `Route::domain($x)` as the id spells it, and where it came from:
     * `['shop.example.test', 'literal']`, `['env(REPORTS_DOMAIN)', 'env:REPORTS_DOMAIN']`,
     * `['config(app.domain)', 'config:app.domain']`, else `['?', 'expression']`.
     *
     * @return array{0: string, 1: string}|null null when the call has no argument
     */
    private function domainOf(?Expr $expr): ?array
    {
        if ($expr === null) {
            return null;
        }
        $literal = $this->literal($expr);
        if ($literal !== null) {
            return [$literal, 'literal'];
        }

        $source = $this->sourceOf($expr);
        if (preg_match('/^(env|config):(.+)$/', $source, $m)) {
            return ["{$m[1]}({$m[2]})", $source];
        }

        return ['?', 'expression'];
    }

    /** `literal`, `env:<KEY>` or `config:<key>` for `env('KEY')` / `config('key')`, else `expression`. */
    private function sourceOf(Expr $expr): string
    {
        if ($this->literal($expr) !== null) {
            return 'literal';
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && in_array($expr->name->toLowerString(), ['env', 'config'], true)) {
            $key = $this->literal($expr->args[0]->value ?? null);
            // The same characters for a domain and a prefix segment (`RouteDefinition::unreadableSegment()`).
            if ($key !== null && preg_match('/^[\w.\-]+$/', $key) === 1) {
                return $expr->name->toLowerString().':'.$key;
            }
        }

        return 'expression';
    }

    private function literal(?Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof String_ => $expr->value,
            $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier && $expr->name->toString() === 'class' => $expr->class->toString(),
            $expr instanceof Expr\BinaryOp\Concat => ($l = $this->literal($expr->left)) !== null && ($r = $this->literal($expr->right)) !== null ? $l.$r : null,
            default => null,
        };
    }

    /** @param  list<Arg>|null  $args @return list<string> */
    private function literalList(?Expr $expr, ?array $args = null): array
    {
        if ($expr instanceof Expr\Array_) {
            return array_values(array_filter(array_map(fn ($i) => $this->literal($i->value), $expr->items), static fn ($v) => $v !== null));
        }
        $all = array_filter(array_map(fn (Arg $a) => $this->literal($a->value), $args ?? []), static fn ($v) => $v !== null);

        return $all !== [] ? array_values($all) : ($this->literal($expr) !== null ? [$this->literal($expr)] : []);
    }

    /** @return array<string, string> */
    private function literalMap(Expr\Array_ $array): array
    {
        $map = [];
        foreach ($array->items as $item) {
            $key = $this->literal($item->key);
            $value = $this->literal($item->value);
            if ($key !== null && $value !== null) {
                $map[$key] = $value;
            }
        }

        return $map;
    }

    private function join(string ...$parts): string
    {
        return implode('/', array_filter(array_map(static fn (string $p): string => trim($p, '/'), $parts), static fn (string $p): bool => $p !== ''));
    }

    /** @return list<string> project-relative paths named by a string, `__DIR__.'...'`, `base_path()` or an array of them */
    private function pathList(Expr $expr, string $file): array
    {
        $exprs = $expr instanceof Expr\Array_ ? array_map(static fn ($i) => $i->value, $expr->items) : [$expr];

        return array_values(array_filter(array_map(fn (Expr $e) => $this->evalPath($e, $file), $exprs)));
    }

    private function evalPath(Expr $expr, string $file): ?string
    {
        $dir = dirname($file);
        $path = match (true) {
            $expr instanceof String_ => $dir.'/'.$expr->value,
            $expr instanceof Expr\BinaryOp\Concat && $expr->left instanceof Node\Scalar\MagicConst\Dir && $expr->right instanceof String_ => $dir.'/'.$expr->right->value,
            $expr instanceof Expr\BinaryOp\Concat && $expr->left instanceof Expr\FuncCall && $expr->right instanceof String_
                && $expr->left->name instanceof Node\Name && $expr->left->name->toString() === 'dirname' => dirname($dir).'/'.$expr->right->value,
            $expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && $expr->name->toString() === 'base_path'
                && ($expr->args[0] ?? null) instanceof Arg && $expr->args[0]->value instanceof String_ => $expr->args[0]->value->value,
            default => null,
        };

        return $path === null ? null : $this->normalize($path);
    }

    private function normalize(string $path): ?string
    {
        $out = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($out === []) {
                    return null;
                }
                array_pop($out);

                continue;
            }
            $out[] = $part;
        }

        return implode('/', $out);
    }

    private function lineOf(string $file, int $line): string
    {
        $this->lines[$file] ??= preg_split('/\R/', $this->files->read($file)) ?: [];

        return $this->lines[$file][$line - 1] ?? '';
    }
}
