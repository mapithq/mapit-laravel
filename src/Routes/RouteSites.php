<?php

namespace Mapit\Routes;

use Closure;
use Mapit\Controllers\DbQueries;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

/**
 * What the code that generates routes goes over (ADR 0042, layer 3): a model or table, a config key, a literal
 * array, a glob of files, a data file, else `unknown`. Pure: it reads the AST and the source it is given,
 * evaluates nothing, and calls `unknown` whatever it cannot classify for sure.
 */
final class RouteSites
{
    /** Calls that read the rows of a query. */
    private const READS = ['get', 'all', 'cursor', 'lazy', 'lazybyid', 'pluck', 'paginate'];

    /** Calls that pick one row, so what follows is no longer a list of the table's rows. */
    private const ONE_ROW = ['first', 'firstorfail', 'find', 'findorfail', 'sole', 'firstorcreate', 'firstornew'];

    /** Collection calls that keep the items of their source (some drop or reorder them). */
    private const KEEPS = [
        'all', 'filter', 'reject', 'where', 'wherein', 'wherenotin', 'wherenotnull', 'sortby', 'sortbydesc', 'sort', 'sortkeys',
        'values', 'keys', 'unique', 'reverse', 'take', 'skip', 'slice', 'map', 'mapwithkeys', 'pluck', 'flatten', 'toarray',
    ];

    /** Functions that keep the items of their first argument. */
    private const WRAPS = ['array_keys', 'array_values', 'array_filter', 'array_unique', 'array_reverse', 'array_flip', 'array_slice', 'iterator_to_array'];

    private const DEPTH = 5;

    private const FACADES = 'Illuminate\Support\Facades\\';

    private const FINDER = 'Symfony\Component\Finder\Finder';

    private const COLLECTIONS = ['Illuminate\Support\Collection', 'Illuminate\Database\Eloquent\Collection'];

    private const PATH_HELPERS = ['base_path', 'app_path', 'resource_path', 'config_path', 'database_path', 'storage_path', 'public_path', 'lang_path'];

    /**
     * @param  Closure(string): bool  $isModel  whether the class is a model the app declares
     * @param  Closure(Expr, string): string  $written  the expression as the source says it
     * @param  Closure(string): bool  $declared  whether the app declares the class
     */
    public function __construct(private readonly Closure $isModel, private readonly Closure $written, private readonly Closure $declared) {}

    /**
     * Whether a resolved class name is the class meant: by its full name, or by the global alias unless the app
     * declares a class of that name. A short name alone says nothing (an app may have a model `Route` or `File`).
     */
    public function is(string $class, string $full, ?string $alias = null): bool
    {
        return $class === $full || ($class === $alias && ! ($this->declared)($class));
    }

    public function isFacade(string $class, string $facade): bool
    {
        return $this->is($class, self::FACADES.$facade, $facade);
    }

    /**
     * @param  Closure(string): ?Expr  $lookup  what a variable holds, when it is assigned exactly once
     * @param  bool  $iterated  the expression is the receiver of `each()`, so a query is read as it stands
     * @return array<string, mixed> `kind` and the keys of that kind
     */
    public function classify(Expr $expr, string $file, Closure $lookup, bool $iterated = false, int $depth = 0): array
    {
        if ($depth > self::DEPTH) {
            return $this->unknown();
        }
        $next = fn (Expr $inner): array => $this->classify($inner, $file, $lookup, false, $depth + 1);

        if ($expr instanceof Expr\Variable) {
            $held = is_string($expr->name) ? $lookup($expr->name) : null;

            return $held === null ? $this->unknown() : $this->classify($held, $file, $lookup, $iterated, $depth + 1);
        }
        if ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if ($item->unpack) {
                    return $this->unknown();
                }
            }

            return ['kind' => 'array', 'count' => count($expr->items)];
        }
        if ($expr instanceof Expr\Include_) {
            return $this->with('data_file', 'path', $expr->expr, $file);
        }

        [$root, $calls] = $this->chain($expr, $lookup);
        if ($root instanceof Expr\FuncCall && $root->name instanceof Name) {
            return $this->fromFunction($root, $calls, $file, $next);
        }
        if ($root instanceof Expr\StaticCall && $root->class instanceof Name && $root->name instanceof Node\Identifier) {
            return $this->fromStatic($root, $calls, $file, $iterated, $next);
        }
        if ($root instanceof Expr\New_ && $root->class instanceof Name && $this->is($root->class->toString(), self::FINDER)) {
            return $this->finder($calls, $file);
        }
        if ($root !== $expr && ($root instanceof Expr\Array_ || $root instanceof Expr\Variable)) {
            return $this->keeping($next($root), $calls);
        }

        return $this->unknown();
    }

    /**
     * The calls of a chain, the first one first, and what it starts from. A variable that is assigned once and
     * holds a call is followed: `$query = X::where(); $query->get()`.
     *
     * @param  Closure(string): ?Expr  $lookup
     * @return array{0: Expr, 1: list<array{name: string|Expr, args: list<Arg>, line: int, node: Expr}>}
     */
    public function chain(Expr $expr, Closure $lookup): array
    {
        $calls = [];
        for ($hops = 0; $hops < 60; $hops++) {
            if ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) {
                array_unshift($calls, $this->call($expr));
                $expr = $expr->var;

                continue;
            }
            if ($expr instanceof Expr\Variable && is_string($expr->name) && $expr->name !== 'this' && $expr->name !== 'router' && $calls !== []) {
                $held = $lookup($expr->name);
                if ($held instanceof Expr\MethodCall || $held instanceof Expr\StaticCall || $held instanceof Expr\FuncCall) {
                    $expr = $held;

                    continue;
                }
            }
            break;
        }

        return [$expr, $calls];
    }

    /**
     * Whether a string in the expression could be an absolute path: no path reaches the graph. What a path helper
     * is given is relative, and so is what follows something in a concatenation.
     */
    public static function absolute(Expr $expr): bool
    {
        $finder = new NodeFinder;
        $relative = [];
        foreach ($finder->findInstanceOf($expr, Expr\BinaryOp\Concat::class) as $concat) {
            $relative[spl_object_id($concat->right)] = true;
        }
        foreach ($finder->findInstanceOf($expr, Expr\FuncCall::class) as $call) {
            if ($call->name instanceof Name && in_array($call->name->getLast(), self::PATH_HELPERS, true) && ($call->args[0] ?? null) instanceof Arg) {
                $head = $call->args[0]->value;
                while ($head instanceof Expr\BinaryOp\Concat) {
                    $head = $head->left;
                }
                $relative[spl_object_id($head)] = true;
            }
        }
        $strings = $finder->find($expr, static fn (Node $n): bool => $n instanceof String_ || $n instanceof InterpolatedString);
        foreach ($strings as $string) {
            if (isset($relative[spl_object_id($string)])) {
                continue;
            }
            // An interpolated string starts with its first part, when that part is text.
            $start = $string instanceof String_ ? $string : ($string->parts[0] ?? null);
            if (($start instanceof String_ || $start instanceof InterpolatedStringPart)
                && preg_match('#^([/\\\\]|[A-Za-z]:[/\\\\]|file://)#', $start->value) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array{name: string|Expr, args: list<Arg>, line: int, node: Expr} */
    private function call(Expr\MethodCall|Expr\NullsafeMethodCall $call): array
    {
        return [
            'name' => $call->name instanceof Node\Identifier ? $call->name->toString() : $call->name,
            'args' => array_values(array_filter($call->args, static fn ($a): bool => $a instanceof Arg)),
            'line' => $call->name->getStartLine(),
            'node' => $call,
        ];
    }

    private function fromFunction(Expr\FuncCall $root, array $calls, string $file, Closure $next): array
    {
        $name = strtolower($root->name->getLast());
        $first = ($root->args[0] ?? null) instanceof Arg ? $root->args[0]->value : null;

        if ($name === 'config') {
            // `config('a.b')` and `config()->get('a.b')`
            if ($first === null && isset($calls[0]) && $calls[0]['name'] === 'get') {
                $first = $calls[0]['args'][0]->value ?? null;
                array_shift($calls);
            }

            return $first instanceof String_ ? $this->keeping(['kind' => 'config', 'key' => $first->value], $calls) : $this->unknown();
        }
        if ($first === null) {
            return $this->unknown();
        }
        if ($name === 'collect') {
            return $this->keeping($next($first), $calls);
        }
        if (in_array($name, self::WRAPS, true)) {
            return $this->keeping($this->uncounted($next($first)), $calls);
        }
        if (in_array($name, ['glob', 'scandir'], true)) {
            return $this->keeping($this->with('files', 'pattern', $first, $file), $calls);
        }
        if ($name === 'json_decode') {
            $path = $this->contentsPath($first);

            return $path === null ? $this->unknown() : $this->keeping($this->with('data_file', 'path', $path, $file), $calls);
        }

        return $this->unknown();
    }

    /** `file_get_contents($x)` and `File::get($x)`: `$x`. */
    private function contentsPath(Expr $expr): ?Expr
    {
        $read = ($expr instanceof Expr\FuncCall && $expr->name instanceof Name && strtolower($expr->name->getLast()) === 'file_get_contents')
            || ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && $this->isFacade($expr->class->toString(), 'File')
                && $expr->name instanceof Node\Identifier && $expr->name->toString() === 'get');

        return $read && ($expr->args[0] ?? null) instanceof Arg ? $expr->args[0]->value : null;
    }

    private function fromStatic(Expr\StaticCall $root, array $calls, string $file, bool $iterated, Closure $next): array
    {
        $class = $root->class->toString();
        $method = strtolower($root->name->toString());
        $first = ($root->args[0] ?? null) instanceof Arg ? $root->args[0]->value : null;
        $names = [$method, ...array_map(static fn (array $c): string => is_string($c['name']) ? strtolower($c['name']) : '', $calls)];

        if ($this->isFacade($class, 'Config')) {
            return in_array($method, ['get', 'array'], true) && $first instanceof String_
                ? $this->keeping(['kind' => 'config', 'key' => $first->value], $calls) : $this->unknown();
        }
        if ($this->isFacade($class, 'File')) {
            if (in_array($method, ['files', 'allfiles', 'glob'], true) && $first !== null) {
                return $this->keeping($this->with('files', 'pattern', $first, $file), $calls);
            }

            return $method === 'json' && $first !== null ? $this->keeping($this->with('data_file', 'path', $first, $file), $calls) : $this->unknown();
        }
        if (in_array($class, self::COLLECTIONS, true)) {
            return $method === 'make' && $first !== null ? $this->keeping($next($first), $calls) : $this->unknown();
        }
        if ($this->is($class, self::FINDER)) {
            return $this->finder($calls, $file);
        }
        if (array_intersect($names, self::ONE_ROW) !== [] || (! $iterated && array_intersect($names, self::READS) === [])) {
            return $this->unknown();
        }
        if ($this->isFacade($class, 'DB')) {
            return $this->database($root, $calls);
        }

        return ($this->isModel)($class) ? ['kind' => 'database', 'model' => $class] : $this->unknown();
    }

    /** `DB::table('t')->...->get()` and `DB::connection('c')->table('t')->...`. */
    private function database(Expr\StaticCall $root, array $calls): array
    {
        $connection = null;
        $all = [['name' => $root->name->toString(), 'args' => array_values(array_filter($root->args, static fn ($a): bool => $a instanceof Arg))], ...$calls];
        foreach ($all as $call) {
            $name = is_string($call['name']) ? strtolower($call['name']) : '';
            $arg = $call['args'][0]->value ?? null;
            if ($name === 'connection') {
                if (! $arg instanceof String_) {
                    return $this->unknown();
                }
                $connection = $arg->value;
            } elseif ($name === 'table') {
                $table = DbQueries::tableName($arg);

                return ['kind' => 'database'] + ($table === null ? [] : ['table' => $connection === null ? $table : "{$connection}.{$table}"]);
            }
        }

        // `DB::select('...')` reads rows too, but its table is in SQL.
        return $this->unknown();
    }

    /** `Finder::create()->files()->in($dir)`. */
    private function finder(array $calls, string $file): array
    {
        foreach ($calls as $call) {
            if ($call['name'] === 'in' && isset($call['args'][0])) {
                return $this->with('files', 'pattern', $call['args'][0]->value, $file);
            }
        }

        return ['kind' => 'files'];
    }

    /**
     * The source after the collection calls that only filter or reshape it; anything else is `unknown`.
     *
     * @param  array<string, mixed>  $source
     */
    private function keeping(array $source, array $calls): array
    {
        foreach ($calls as $call) {
            if (! is_string($call['name']) || ! in_array(strtolower($call['name']), self::KEEPS, true)) {
                return $this->unknown();
            }
        }

        return $calls === [] ? $source : $this->uncounted($source);
    }

    /** @param  array<string, mixed>  $source  the number of items is no longer known once they are filtered */
    private function uncounted(array $source): array
    {
        unset($source['count']);

        return $source;
    }

    /** `{kind, $key: the expression as written}`; a path with an absolute literal is left out. */
    private function with(string $kind, string $key, Expr $expr, string $file): array
    {
        return ['kind' => $kind] + (self::absolute($expr) ? [] : [$key => ($this->written)($expr, $file)]);
    }

    /** @return array{kind: string} */
    private function unknown(): array
    {
        return ['kind' => 'unknown'];
    }
}
