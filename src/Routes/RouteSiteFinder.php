<?php

namespace Mapit\Routes;

use Mapit\Controllers\ClassKinds;
use Mapit\Support\ProjectFiles;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use Throwable;

/**
 * Finds the places that generate routes from something the reader of the code cannot list (ADR 0042, layer 3):
 * a registration inside a loop that uses the loop variable, `Route::{$expr}`, a `require` of a path that is not
 * literal, a call of a route macro the app defines, `loadRoutesFrom()` in an app provider, route attributes and
 * Folio. It only looks: the routes the static reader reads stay as they are.
 *
 * `StaticRouteReader` hands it every scope it walks (`scope()`); the app's service providers are read here.
 * A site's line is the line a backtrace reports for the registration, so that a runtime route joins it.
 */
final class RouteSiteFinder
{
    private const REGISTER = [
        'get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match', 'view', 'inertia', 'redirect', 'permanentRedirect',
        'resource', 'apiResource', 'resources', 'apiResources', 'singleton', 'apiSingleton', 'group',
    ];

    /** Registered when the pending object is destroyed, at the end of the statement: the last line of the chain. */
    private const PENDING = ['resource', 'apiResource', 'singleton', 'apiSingleton'];

    private const PATH_HELPERS = ['base_path', 'app_path', 'resource_path', 'config_path', 'database_path', 'storage_path', 'public_path', 'dirname', 'realpath'];

    /** Chained calls whose arguments change which routes there are, their URIs or their names. */
    private const SHAPES = ['prefix', 'name', 'as', 'only', 'except', 'names', 'parameters'];

    private const ATTRIBUTES = 'Spatie\\RouteAttributes\\Attributes\\';

    private const ROUTING = ['Illuminate\Routing\Router', 'Illuminate\Routing\RouteRegistrar'];

    private const FOLIO = 'Laravel\Folio\Folio';

    private const ROUTE_ATTRIBUTES = ['Get', 'Post', 'Put', 'Patch', 'Delete', 'Options', 'Any', 'Route', 'Fallback', 'Resource', 'ApiResource'];

    private readonly RouteSites $sites;

    private ClassKinds $kinds;

    /** @var list<array{stmts: array<Node>, file: string, guards: list<string>, routes: bool, provider: ?string}> */
    private array $scopes = [];

    /** @var array<string, array<string, mixed>> by `file:line` */
    private array $found = [];

    /** @var array<string, array{file: string, line: int}> route macros of the app that register routes */
    private array $macros = [];

    /** @var array<string, string> */
    private array $sources = [];

    public function __construct(private readonly ProjectFiles $files)
    {
        $locator = new ClassLocator($files);
        $this->kinds = new ClassKinds($locator, $files);
        $this->sites = new RouteSites(
            fn (string $class): bool => $this->kinds->of($class) === ClassKinds::MODEL,
            $this->written(...),
            static fn (string $class): bool => $locator->declaration($class) !== null,
        );
    }

    /**
     * A file, closure or method the static reader walked, with the conditions it was reached under.
     *
     * @param  array<Node>  $stmts
     * @param  list<string>  $guards
     */
    public function scope(array $stmts, string $file, array $guards): void
    {
        $this->scopes[] = ['stmts' => $stmts, 'file' => $file, 'guards' => $guards, 'routes' => true, 'provider' => null];
    }

    /**
     * @param  callable(string): bool  $registered  whether a route service provider is one the app lists
     * @return list<array<string, mixed>> `{file, line, kind, ...}`, by file and line
     */
    public function found(?callable $registered = null): array
    {
        $this->found = [];
        $this->macros = $this->macros();
        $scopes = [...$this->scopes, ...$this->providerScopes($registered)];
        foreach ($scopes as $scope) {
            $this->walk($scope['stmts'], [
                'file' => $scope['file'], 'guards' => $scope['guards'], 'routes' => $scope['routes'], 'provider' => $scope['provider'],
                'scope' => ['stmts' => $scope['stmts'], 'params' => [], 'uses' => [], 'parent' => null], 'frames' => [],
            ]);
        }
        $this->attributes();

        $found = array_values($this->found);
        usort($found, static fn (array $a, array $b): int => strcmp($a['file'], $b['file']) ?: $a['line'] <=> $b['line']);

        return $found;
    }

    // ---------------------------------------------------------------- walking

    /**
     * @param  array<Node>  $stmts
     * @param  array<string, mixed>  $ctx
     */
    private function walk(array $stmts, array $ctx): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\ClassLike || $stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\ClassMethod) {
                continue;
            }
            match (true) {
                $stmt instanceof Stmt\Expression => $this->expr($stmt->expr, $ctx),
                $stmt instanceof Stmt\Return_ => $stmt->expr === null ? null : $this->expr($stmt->expr, $ctx),
                $stmt instanceof Stmt\If_ => $this->branches($stmt, $ctx),
                $stmt instanceof Stmt\TryCatch => $this->attempt($stmt, $ctx),
                $stmt instanceof Stmt\Foreach_ => $this->each($stmt, $ctx),
                $stmt instanceof Stmt\For_, $stmt instanceof Stmt\While_, $stmt instanceof Stmt\Do_ => $this->loop($stmt, $ctx),
                default => $this->sub($stmt, $ctx),
            };
        }
    }

    private function sub(Node $node, array $ctx): void
    {
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->{$name};
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Stmt) {
                    $this->walk([$child], $ctx);
                }
            }
        }
    }

    private function branches(Stmt\If_ $if, array $ctx): void
    {
        $under = fn (array $stmts, string $guard) => $this->walk($stmts, [...$ctx, 'guards' => [...$ctx['guards'], $guard]]);
        $under($if->stmts, $this->guard($if->cond, $ctx['file']));
        foreach ($if->elseifs as $elseif) {
            $under($elseif->stmts, $this->guard($elseif->cond, $ctx['file']));
        }
        if ($if->else !== null) {
            $under($if->else->stmts, '! ('.$this->guard($if->cond, $ctx['file']).')');
        }
    }

    private function attempt(Stmt\TryCatch $try, array $ctx): void
    {
        $this->walk($try->stmts, [...$ctx, 'guards' => [...$ctx['guards'], 'try']]);
        foreach ($try->catches as $catch) {
            $this->walk($catch->stmts, $ctx);
        }
        $this->walk($try->finally?->stmts ?? [], $ctx);
    }

    private function each(Stmt\Foreach_ $loop, array $ctx): void
    {
        $vars = $this->bound([$loop->keyVar, $loop->valueVar]);
        $this->walk($loop->stmts, $this->frame($ctx, $vars, $loop->expr, $loop->stmts));
    }

    /** `for` and `while` say nothing about where their items come from. */
    private function loop(Stmt\For_|Stmt\While_|Stmt\Do_ $loop, array $ctx): void
    {
        $vars = [];
        foreach ((new NodeFinder)->find($loop, static fn (Node $n): bool => $n instanceof Expr\Assign || $n instanceof Expr\PostInc || $n instanceof Expr\PreInc || $n instanceof Expr\PostDec || $n instanceof Expr\PreDec) as $write) {
            $vars = [...$vars, ...$this->bound([$write->var])];
        }
        $this->walk($loop->stmts, $this->frame($ctx, $vars, null, $loop->stmts));
    }

    /**
     * A loop: the variables it binds, with those its body makes from them, and what it goes over. A loop over
     * something made from an outer loop's variable goes over what that loop does.
     *
     * @param  list<string>  $vars
     * @param  array<Node>  $body
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function frame(array $ctx, array $vars, ?Expr $iterable, array $body, bool $receiver = false): array
    {
        $outer = $iterable === null ? [] : $this->matching($this->used($iterable), $ctx['frames']);
        $source = match (true) {
            $outer !== [] => $this->source($outer),
            $iterable === null => ['kind' => 'unknown'],
            default => $this->sites->classify($iterable, $ctx['file'], $this->lookup($ctx['scope']), $receiver),
        };

        $assigns = (new NodeFinder)->find($body, static fn (Node $n): bool => $n instanceof Expr\Assign || $n instanceof Expr\AssignOp);
        do {
            $before = count($vars);
            foreach ($assigns as $assign) {
                if (array_intersect($this->used($assign->expr), $vars) !== []) {
                    $vars = array_values(array_unique([...$vars, ...$this->bound([$assign->var])]));
                }
            }
        } while (count($vars) > $before);

        $ctx['frames'][] = ['vars' => $vars, 'source' => $source];

        return $ctx;
    }

    /** @param  array<?Node>  $targets @return list<string> the variables a write or a `foreach` binds */
    private function bound(array $targets): array
    {
        $names = [];
        foreach (array_filter($targets) as $target) {
            while ($target instanceof Expr\ArrayDimFetch || $target instanceof Expr\PropertyFetch) {
                $target = $target->var;
            }
            if ($target instanceof Expr\Variable && is_string($target->name)) {
                $names[] = $target->name;
            } elseif ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
                $names = [...$names, ...$this->bound(array_map(static fn ($item) => $item?->value, $target->items))];
            }
        }

        return $names;
    }

    /**
     * The variables an expression reads. A closure reads what it names in `use`; an arrow function reads what its
     * body reads but its parameters.
     *
     * @return list<string>
     */
    private function used(Node $node): array
    {
        if ($node instanceof Expr\Closure) {
            return array_values(array_filter(array_map(static fn (Node\ClosureUse $use) => $use->var->name, $node->uses), 'is_string'));
        }
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            return [$node->name];
        }
        $names = [];
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->{$name};
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node) {
                    $names = [...$names, ...$this->used($child)];
                }
            }
        }
        if ($node instanceof Expr\ArrowFunction) {
            $names = array_diff($names, $this->params($node));
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    private function params(Expr\Closure|Expr\ArrowFunction $function): array
    {
        return $this->bound(array_map(static fn (Node\Param $p) => $p->var, $function->params));
    }

    /**
     * @param  list<string>  $used
     * @param  list<array{vars: list<string>, source: array<string, mixed>}>  $frames
     * @return list<array{vars: list<string>, source: array<string, mixed>}>
     */
    private function matching(array $used, array $frames): array
    {
        return array_values(array_filter($frames, static fn (array $frame): bool => array_intersect($used, $frame['vars']) !== []));
    }

    /**
     * What a registration that uses these loops' variables comes from. A literal array beside data says nothing
     * about the data; two different sources cannot be told apart.
     *
     * @param  non-empty-list<array{source: array<string, mixed>}>  $frames
     * @return array<string, mixed>
     */
    private function source(array $frames): array
    {
        $sources = array_column($frames, 'source');
        $data = array_values(array_filter($sources, static fn (array $s): bool => $s['kind'] !== 'array'));
        if ($data === []) {
            return count($sources) === 1 ? $sources[0] : ['kind' => 'array'];
        }

        return count(array_unique(array_map('serialize', $data))) === 1 ? $data[0] : ['kind' => 'unknown'];
    }

    // ----------------------------------------------------------------- calls

    private function expr(Expr $expr, array $ctx): void
    {
        if ($expr instanceof Expr\ErrorSuppress) {
            $this->expr($expr->expr, $ctx);
        } elseif ($expr instanceof Expr\Include_) {
            $this->include($expr, $ctx);
        } elseif ($expr instanceof Expr\Assign || $expr instanceof Expr\AssignRef) {
            // `$x = require ...` reads a value; a call may register and keep what it returns.
            if (! $expr->expr instanceof Expr\Include_) {
                $this->expr($expr->expr, $ctx);
            }
        } elseif ($expr instanceof Expr\Ternary) {
            $guard = $this->guard($expr->cond, $ctx['file']);
            if ($expr->if !== null) {
                $this->expr($expr->if, [...$ctx, 'guards' => [...$ctx['guards'], $guard]]);
            }
            $this->expr($expr->else, [...$ctx, 'guards' => [...$ctx['guards'], "! ({$guard})"]]);
        } elseif ($expr instanceof Expr\FuncCall && $expr->name instanceof Name && strtolower($expr->name->getLast()) === 'array_map') {
            $callback = ($expr->args[0] ?? null) instanceof Arg ? $expr->args[0]->value : null;
            $items = ($expr->args[1] ?? null) instanceof Arg ? $expr->args[1]->value : null;
            if (($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) && $items !== null) {
                $this->callback($callback, $items, $ctx);
            }
        } elseif ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall || $expr instanceof Expr\StaticCall) {
            $this->calls($expr, $ctx);
        }
    }

    private function calls(Expr $expr, array $ctx): void
    {
        $lookup = $this->lookup($ctx['scope']);
        [$root, $calls] = $this->sites->chain($expr, $lookup);

        // `$items->each(...)` and `Model::each(...)`
        $last = $calls === [] ? null : $calls[array_key_last($calls)];
        $each = $last !== null ? $last : ($root instanceof Expr\StaticCall ? $this->staticCall($root) : null);
        if ($each !== null && $each['name'] === 'each' && ! $this->isRouter($root)) {
            $callback = $each['args'][0]->value ?? null;
            if ($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) {
                $receiver = $last === null ? $root : ($each['node'] instanceof Expr\MethodCall ? $each['node']->var : $root);
                $this->callback($callback, $receiver, $ctx, receiver: true);
            }

            return;
        }

        if ($root instanceof Expr\Variable && $root->name === 'this' && $ctx['provider'] !== null) {
            $first = $calls[0] ?? null;
            if ($first !== null && $first['name'] === 'loadRoutesFrom' && isset($first['args'][0]) && ! $this->literalPath($first['args'][0]->value)) {
                $this->add($ctx, $first['line'], ['kind' => 'package', 'provider' => $ctx['provider']]);
            }
            foreach ($calls as $call) {
                $this->closures($call['args'], $ctx);
            }

            return;
        }
        if (! $this->isRouter($root)) {
            // `$this->app->booted(function () { ... })` in a provider.
            if ($ctx['provider'] !== null) {
                foreach ($calls as $call) {
                    $this->closures($call['args'], $ctx);
                }
            }

            return;
        }
        if ($root instanceof Expr\StaticCall) {
            array_unshift($calls, $this->staticCall($root));
        }
        $this->registration($calls, $ctx);
    }

    /** @return array{name: string|Expr, args: list<Arg>, line: int, node: Expr} */
    private function staticCall(Expr\StaticCall $call): array
    {
        return [
            'name' => $call->name instanceof Node\Identifier ? $call->name->toString() : $call->name,
            'args' => array_values(array_filter($call->args, static fn ($a): bool => $a instanceof Arg)),
            'line' => $call->name->getStartLine(),
            'node' => $call,
        ];
    }

    private function isRouter(Expr $root): bool
    {
        return ($root instanceof Expr\StaticCall && $root->class instanceof Name && $this->isRoutingClass($root->class->toString()))
            || ($root instanceof Expr\Variable && $root->name === 'router')
            || ($root instanceof Expr\FuncCall && $root->name instanceof Name && $root->name->getLast() === 'app'
                && ($root->args[0] ?? null) instanceof Arg && $root->args[0]->value instanceof String_ && $root->args[0]->value->value === 'router');
    }

    /** The `Route` facade or its alias, or the classes behind it. */
    private function isRoutingClass(string $class): bool
    {
        return in_array($class, self::ROUTING, true) || $this->sites->isFacade($class, 'Route');
    }

    /**
     * A `Route::` chain: whether it registers from what the reader cannot list.
     *
     * @param  list<array{name: string|Expr, args: list<Arg>, line: int, node: Expr}>  $calls
     */
    private function registration(array $calls, array $ctx): void
    {
        $terminal = null;
        foreach ($calls as $i => $call) {
            $name = $call['name'];
            if ($name === 'macro') {
                return; // a definition
            }
            if (! is_string($name) || in_array($name, self::REGISTER, true) || isset($this->macros[$name])) {
                $terminal = $i;
                break;
            }
        }
        if ($terminal === null) {
            return;
        }
        $call = $calls[$terminal];
        $name = $call['name'];
        $line = is_string($name) && in_array($name, self::PENDING, true) ? $calls[array_key_last($calls)]['line'] : $call['line'];

        [$used, $body] = $this->registeredWith($calls, $terminal);
        $frames = $this->matching($used, $ctx['frames']);
        $macro = is_string($name) && isset($this->macros[$name]) && ! in_array($name, self::REGISTER, true);

        if ($name === 'group' && $body !== null && ! $body instanceof Expr\Closure && ! $body instanceof Expr\ArrowFunction) {
            // A group of a file: `group($file)` loads routes from a path the reader cannot read.
            $inner = $this->matching($this->used($body), $ctx['frames']);
            if ($frames !== [] || ! $this->literalPath($body)) {
                $all = [...$frames, ...$inner];
                $this->add($ctx, $line, $all === [] ? $this->classified($body, $ctx) : $this->source($all));
            }
        } elseif ($frames !== []) {
            $this->add($ctx, $line, $this->source($frames));
        } elseif ($macro) {
            $this->add($ctx, $line, ['kind' => 'macro', 'macro' => $name, 'defined_at' => $this->macros[$name]]);
        } elseif (! is_string($name)) {
            $this->add($ctx, $line, ['kind' => 'unknown']);
        }

        // A group's body and what a macro is handed register routes; a route's own action does not.
        if ($name === 'group' || $macro) {
            foreach ($calls as $other) {
                $this->closures($other['args'], $ctx);
            }
        }
    }

    /**
     * The variables a registration takes its URI, name or number of routes from, and the body of a group, which
     * is read on its own.
     *
     * @param  list<array{name: string|Expr, args: list<Arg>, line: int, node: Expr}>  $calls
     * @return array{0: list<string>, 1: ?Expr}
     */
    private function registeredWith(array $calls, int $terminal): array
    {
        $name = $calls[$terminal]['name'];
        $used = is_string($name) ? [] : $this->used($name);
        $body = null;
        foreach ($calls as $i => $call) {
            if ($i !== $terminal && ! in_array($call['name'], self::SHAPES, true)) {
                continue;
            }
            foreach ($call['args'] as $j => $arg) {
                if ($i === $terminal && $name === 'group') {
                    if ($j === array_key_last($call['args'])) {
                        $body = $arg->value;

                        continue;
                    }
                    // `group(['prefix' => ..., 'as' => ...], ...)`: a domain or a middleware shapes nothing.
                    if ($arg->value instanceof Expr\Array_) {
                        foreach ($arg->value->items as $item) {
                            if (! $item->key instanceof String_ || in_array($item->key->value, self::SHAPES, true)) {
                                $used = [...$used, ...$this->used($item->value)];
                            }
                        }

                        continue;
                    }
                }
                $used = [...$used, ...$this->used($arg->value)];
            }
        }

        return [$used, $body];
    }

    /** The closures passed to a group or a macro are read with the loops whose variables they see. */
    private function closures(array $args, array $ctx): void
    {
        foreach ($args as $arg) {
            $function = $arg->value;
            if (! $function instanceof Expr\Closure && ! $function instanceof Expr\ArrowFunction) {
                continue;
            }
            $this->enter($function, $ctx);
        }
    }

    /** `each()` and `array_map()`: the callback is the body of a loop over `$items`. */
    private function callback(Expr\Closure|Expr\ArrowFunction $callback, Expr $items, array $ctx, bool $receiver = false): void
    {
        $body = $callback instanceof Expr\Closure ? $callback->stmts : [new Stmt\Expression($callback->expr)];
        $framed = $this->frame($ctx, $this->params($callback), $items, $body, $receiver);
        $this->enter($callback, $ctx, $framed['frames'][array_key_last($framed['frames'])]);
    }

    /** @param  array{vars: list<string>, source: array<string, mixed>}|null  $loop  the loop the function is the body of */
    private function enter(Expr\Closure|Expr\ArrowFunction $function, array $ctx, ?array $loop = null): void
    {
        $params = $this->params($function);
        // What the function sees of the loops around it: what it `use`s, or all but its parameters.
        $sees = $function instanceof Expr\Closure ? $this->used($function) : null;
        $ctx['frames'] = array_map(static function (array $frame) use ($sees, $params): array {
            $frame['vars'] = array_values($sees === null ? array_diff($frame['vars'], $params) : array_intersect($frame['vars'], $sees));

            return $frame;
        }, $ctx['frames']);
        if ($loop !== null) {
            $ctx['frames'][] = $loop;
        }

        $body = $function instanceof Expr\Closure ? $function->stmts : [new Stmt\Expression($function->expr)];
        $ctx['scope'] = ['stmts' => $body, 'params' => $params, 'uses' => $sees, 'parent' => $ctx['scope']];
        $this->walk($body, $ctx);
    }

    private function include(Expr\Include_ $include, array $ctx): void
    {
        $path = $include->expr;
        $frames = $this->matching($this->used($path), $ctx['frames']);
        if ($frames === [] && $this->literalPath($path)) {
            return;
        }
        $source = $frames === [] ? $this->classified($path, $ctx) : $this->source($frames);
        // A provider requires helpers in loops too: there, only a path that speaks of routes counts.
        if (! $ctx['routes'] && stripos($this->written($path, $ctx['file']).' '.($source['pattern'] ?? ''), 'route') === false) {
            return;
        }
        // PHP reports a `require` on the last line of its expression.
        $this->add($ctx, $include->getEndLine(), $source);
    }

    /** @return array<string, mixed> */
    private function classified(Expr $path, array $ctx): array
    {
        return $this->sites->classify($path, $ctx['file'], $this->lookup($ctx['scope']));
    }

    /** Whether a path is written out: literals, `__DIR__` and the path helpers on literals. */
    private function literalPath(Expr $path): bool
    {
        return (new NodeFinder)->findFirst($path, static fn (Node $n): bool => $n instanceof Expr\Variable
            || $n instanceof Expr\PropertyFetch || $n instanceof Expr\StaticPropertyFetch || $n instanceof Expr\MethodCall
            || $n instanceof Expr\StaticCall || ($n instanceof Expr\FuncCall
                && ! ($n->name instanceof Name && in_array($n->name->getLast(), self::PATH_HELPERS, true)))) === null;
    }

    private function add(array $ctx, int $line, array $source): void
    {
        $key = "{$ctx['file']}:{$line}";
        if (isset($this->found[$key])) {
            // Two registrations on one line cannot be told apart at runtime.
            if ($this->found[$key]['kind'] !== $source['kind']) {
                $this->found[$key] = array_intersect_key($this->found[$key], ['file' => 1, 'line' => 1, 'guard' => 1]) + ['kind' => 'unknown'];
            }

            return;
        }
        $this->found[$key] = ['file' => $ctx['file'], 'line' => $line] + $source + ($ctx['guards'] === [] ? [] : ['guard' => $ctx['guards']]);
    }

    // ------------------------------------------------------------- variables

    /**
     * What a variable holds, when the scope writes it exactly once, by a plain `=`; a closure's `use` and an
     * arrow function take it from the scope around.
     */
    private function lookup(array $scope): \Closure
    {
        return function (string $name) use ($scope): ?Expr {
            for ($at = $scope; $at !== null; $at = $at['parent']) {
                if (in_array($name, $at['params'], true)) {
                    return null;
                }
                $writes = $this->writes($at['stmts'], $name);
                if ($writes !== []) {
                    return count($writes) === 1 && $writes[0] instanceof Expr\Assign && $writes[0]->var instanceof Expr\Variable ? $writes[0]->expr : null;
                }
                // A closure sees only what it names.
                if (is_array($at['uses']) && $at['parent'] !== null && ! in_array($name, $at['uses'], true)) {
                    return null;
                }
            }

            return null;
        };
    }

    /** @return list<Node> every node in the statements that can change the variable */
    private function writes(array $stmts, string $name): array
    {
        return (new NodeFinder)->find($stmts, function (Node $n) use ($name): bool {
            $targets = match (true) {
                $n instanceof Expr\Assign, $n instanceof Expr\AssignOp, $n instanceof Expr\AssignRef,
                $n instanceof Expr\PostInc, $n instanceof Expr\PreInc, $n instanceof Expr\PostDec, $n instanceof Expr\PreDec => [$n->var],
                $n instanceof Stmt\Foreach_ => [$n->keyVar, $n->valueVar],
                $n instanceof Node\ClosureUse && $n->byRef => [$n->var],
                $n instanceof Stmt\Unset_ => $n->vars,
                $n instanceof Expr\FuncCall && $n->name instanceof Name && in_array($n->name->toLowerString(), ['array_push', 'array_unshift', 'array_pop', 'array_shift', 'array_splice'], true) => [($n->args[0] ?? null) instanceof Arg ? $n->args[0]->value : null],
                default => [],
            };

            return in_array($name, $this->bound($targets), true);
        });
    }

    // ------------------------------------------------- the app's providers

    /**
     * Every method of the app's service providers: they load module routes, and register routes the static
     * reader does not read.
     *
     * @return list<array{stmts: array<Node>, file: string, guards: list<string>, routes: bool, provider: ?string}>
     */
    private function providerScopes(?callable $registered): array
    {
        $scopes = [];
        foreach ($this->files->app() as $file) {
            foreach ($this->classes($file, 'ServiceProvider') as $class) {
                if ($class->extends === null || ! str_ends_with($class->extends->getLast(), 'ServiceProvider') || $class->namespacedName === null) {
                    continue;
                }
                $routes = str_ends_with($class->extends->getLast(), 'RouteServiceProvider');
                $name = $class->namespacedName->toString();
                if ($routes && $registered !== null && ! $registered($name)) {
                    continue;
                }
                foreach ($class->getMethods() as $method) {
                    $scopes[] = ['stmts' => $method->stmts ?? [], 'file' => $file, 'guards' => [], 'routes' => $routes, 'provider' => $name];
                }
            }
        }

        return $scopes;
    }

    /** @return list<Stmt\Class_> the classes of an app file that mentions `$needle` */
    private function classes(string $file, string $needle): array
    {
        try {
            if (! str_contains($this->files->read($file), $needle)) {
                return [];
            }

            return (new NodeFinder)->findInstanceOf($this->files->stmts($file), Stmt\Class_::class);
        } catch (Throwable) {
            return []; // a file that does not parse tells nothing
        }
    }

    /** @return array<string, array{file: string, line: int}> the macros whose body registers routes */
    private function macros(): array
    {
        $macros = [];
        foreach ($this->files->app() as $file) {
            try {
                if (! str_contains($this->files->read($file), '::macro')) {
                    continue;
                }
                $calls = (new NodeFinder)->find($this->files->stmts($file), fn (Node $n): bool => $n instanceof Expr\StaticCall
                    && $n->class instanceof Name && $this->isRoutingClass($n->class->toString())
                    && $n->name instanceof Node\Identifier && $n->name->toString() === 'macro');
            } catch (Throwable) {
                continue;
            }
            foreach ($calls as $call) {
                $name = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
                $body = ($call->args[1] ?? null) instanceof Arg ? $call->args[1]->value : null;
                if ($name instanceof String_ && ($body instanceof Expr\Closure || $body instanceof Expr\ArrowFunction) && $this->registers($body)) {
                    $macros[$name->value] ??= ['file' => $file, 'line' => $call->name->getStartLine()];
                }
            }
        }

        return $macros;
    }

    private function registers(Node $body): bool
    {
        return (new NodeFinder)->findFirst($body, fn (Node $n): bool => $n instanceof Expr\Include_
            || (($n instanceof Expr\StaticCall || $n instanceof Expr\MethodCall)
                && (! $n->name instanceof Node\Identifier || in_array($n->name->toString(), self::REGISTER, true))
                && ($n instanceof Expr\StaticCall
                    ? $n->class instanceof Name && $this->isRoutingClass($n->class->toString())
                    : $this->onRouter($n)))) !== null;
    }

    /** `$this->get()` (in a macro, `$this` is the router), `$router->get()` and `Route::prefix()->get()`. */
    private function onRouter(Expr\MethodCall $call): bool
    {
        $root = $call->var;
        while ($root instanceof Expr\MethodCall) {
            $root = $root->var;
        }

        return $this->isRouter($root) || ($root instanceof Expr\Variable && $root->name === 'this');
    }

    // ----------------------------------------------------- attributes, Folio

    private function attributes(): void
    {
        $packages = $this->packages();
        if (isset($packages['laravel/folio'])) {
            $this->folio();
        }
        if (! isset($packages['spatie/laravel-route-attributes'])) {
            return;
        }
        $first = null;
        $classes = 0;
        foreach ($this->files->app() as $file) {
            foreach ($this->classes($file, self::ATTRIBUTES) as $class) {
                $attributes = (new NodeFinder)->find($class, static fn (Node $n): bool => $n instanceof Node\Attribute
                    && str_starts_with($n->name->toString(), self::ATTRIBUTES)
                    && in_array($n->name->getLast(), self::ROUTE_ATTRIBUTES, true));
                if ($attributes !== []) {
                    $classes++;
                    $first ??= ['file' => $file, 'line' => $attributes[0]->getStartLine()];
                }
            }
        }
        // The package registers from its own code, so the site is where the first attribute is.
        if ($first !== null) {
            $this->found["{$first['file']}:{$first['line']}"] = $first + ['kind' => 'attributes', 'classes' => $classes];
        }
    }

    private function folio(): void
    {
        foreach ([...$this->files->app(), ...$this->files->routes()] as $file) {
            try {
                if (! str_contains($this->files->read($file), 'Folio')) {
                    continue;
                }
                $calls = (new NodeFinder)->find($this->files->stmts($file), fn (Node $n): bool => $n instanceof Expr\StaticCall
                    && $n->class instanceof Name && $this->sites->is($n->class->toString(), self::FOLIO, 'Folio')
                    && $n->name instanceof Node\Identifier && in_array($n->name->toString(), ['path', 'route'], true));
            } catch (Throwable) {
                continue;
            }
            foreach ($calls as $call) {
                $path = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
                if ($path !== null) {
                    $line = $call->name->getStartLine();
                    $paths = RouteSites::absolute($path) ? [] : [$this->written($path, $file)];
                    $this->found["{$file}:{$line}"] = ['file' => $file, 'line' => $line, 'kind' => 'folio', 'paths' => $paths];
                }
            }
        }
    }

    /** @return array<string, true> the packages `composer.lock` installs */
    private function packages(): array
    {
        $lock = is_file($this->files->path('composer.lock')) ? json_decode($this->files->read('composer.lock'), true) : null;
        $names = array_column([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])], 'name');

        return array_fill_keys($names, true);
    }

    // ---------------------------------------------------------------- source

    /** A condition as written; one with an absolute path in it is not written out. */
    private function guard(Expr $condition, string $file): string
    {
        return RouteSites::absolute($condition) ? '?' : $this->written($condition, $file);
    }

    private function written(Expr $expr, string $file): string
    {
        $this->sources[$file] ??= $this->files->read($file);
        $start = $expr->getStartFilePos();
        $end = $expr->getEndFilePos();
        $text = $start >= 0 && $end >= $start
            ? substr($this->sources[$file], $start, $end - $start + 1)
            : (new Standard)->prettyPrintExpr($expr);
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 197).'...' : $text;
    }
}
