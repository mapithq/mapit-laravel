<?php

namespace Mapit\Controllers;

use Mapit\Externals\SdkRegistry;
use Mapit\Externals\ServiceConfig;
use Mapit\Graph\Confidence;
use Mapit\Graph\EdgeType;
use Mapit\Inertia\PropReader;
use Mapit\Routes\ClassLocator;
use Mapit\Support\NameWrapper;
use Mapit\Support\ProjectFiles;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use WeakMap;

/**
 * Walks one method or closure body in source order and states what it does. Types are
 * known only where the code says so (type-hints, `new`, `app(X::class)`, a model
 * returned by a query); calls on anything else are skipped. `$this->helper()` is
 * walked as part of the calling method.
 *
 * A type is `['class' => FQCN, 'via' => how it got there]`; an HTTP client also keeps its
 * `base` URL expression and a filesystem its `disk`. A database connection keeps its
 * `connection` name, and a query builder the `query` it has built so far (ADR 0038):
 * `table` (null when unknown) with its `table_via`, `unread` (why the table of `table()`
 * cannot be read), `named` (it says where it queries), `connection`, `method` and `line`
 * (the first call after `table()`), `reads` (joins and subqueries; a null `table` has a
 * `reason`) and `nested` (a closure's parameter). A connection is its name, null for the
 * default, or `['unread' => reason]`.
 */
final class MethodAnalyzer
{
    private const FACADES = 'Illuminate\Support\Facades\\';

    private const HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head'];

    private const DISPATCHES = ['dispatch', 'dispatchsync', 'dispatchafterresponse', 'dispatchif', 'dispatchunless'];

    private const NOTIFIES = ['notify', 'notifynow'];

    private const MAILS = ['send', 'sendnow', 'queue', 'later'];

    private const PENDING_REQUEST = 'Illuminate\Http\Client\PendingRequest';

    /** View methods that return the rendered string (ADR 0037). */
    private const TO_STRING = ['render', 'tohtml', 'rendersections', 'fragment', 'fragments'];

    private const HTTP_CLIENTS = [self::PENDING_REQUEST, 'Illuminate\Http\Client\Factory'];

    /** Disk methods that reach the storage service; `url()` and `path()` only build strings. */
    private const DISK_REQUESTS = [
        'put', 'putfile', 'putfileas', 'writestream', 'append', 'prepend', 'get', 'json', 'readstream', 'download', 'response',
        'exists', 'missing', 'fileexists', 'filemissing', 'directoryexists', 'size', 'lastmodified', 'mimetype', 'checksum',
        'delete', 'copy', 'move', 'files', 'allfiles', 'directories', 'alldirectories', 'makedirectory', 'deletedirectory',
        'setvisibility', 'getvisibility',
    ];

    private const GATE_CHECKS = ['authorize', 'allows', 'denies', 'check', 'inspect'];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var array<string, array{class: string, via: string}> local variables */
    private array $locals = [];

    /** @var array<string, array{class: string, via: string}> properties of `$this` */
    private array $properties = [];

    /** @var array<string, true> helpers already walked */
    private array $helpers = [];

    /** @var array<string, Expr> `$x` or `this->x` => the string or config call it was given */
    private array $values = [];

    /** @var array<string, true> client factories being typed, against recursion */
    private array $returning = [];

    /** @var WeakMap<Expr, 'returned'|'subquery'> what becomes of a query written here */
    private WeakMap $fates;

    /** @var WeakMap<Expr, array<string, mixed>> the builder type of a query chain that was not run */
    private WeakMap $builders;

    /** @var WeakMap<Node\Arg, true> arguments of builder methods, walked with their query */
    private WeakMap $walked;

    /** @var list<array<string, mixed>>|null reads of the inner queries of the builder argument being walked */
    private ?array $inner = null;

    /** Directly inside a closure given to a builder method: what it returns is part of that query. */
    private bool $inSubquery = false;

    /** The expression `chain()` is reading. */
    private ?Expr $current = null;

    /** @var WeakMap<Expr, array<string, mixed>> `renders` meta of a view that the code around it turns into a string */
    private WeakMap $stringified;

    /** @var array<string, string>|null the app's views, as `ProjectFiles::viewNames()` */
    private ?array $views = null;

    private string $class = '';

    /** The class that declares the method being walked: what `self::` names. */
    private string $self = '';

    /** @var array<string, list<string>>|null class => the app's classes that extend it, lower-cased keys */
    private ?array $children = null;

    private string $file = '';

    public function __construct(
        private readonly ClassLocator $locator,
        private readonly ClassKinds $kinds,
        private readonly ServiceConfig $config,
        /** The app has `inertia-laravel`: `Inertia::render()` and `inertia()` name pages. */
        private readonly bool $inertia = false,
        /** The app's own functions that end in `view()` (ADR 0037). */
        private readonly ?ViewHelpers $viewHelpers = null,
        /** Read for the subclasses that may redeclare a `static::` constant. */
        private readonly ?ProjectFiles $files = null,
    ) {
        $this->fates = new WeakMap;
        $this->builders = new WeakMap;
        $this->walked = new WeakMap;
        $this->stringified = new WeakMap;
    }

    /** @return list<Finding> empty when the app does not declare the method */
    public function method(string $class, string $method): array
    {
        $found = $this->find($class, $method);
        if ($found === null) {
            return [];
        }
        $this->reset($class, $found['file']);
        $this->self = $found['scope'];
        $this->properties = $this->propertiesOf($class);
        $this->helpers[strtolower($method)] = true;
        $this->body($found['node']);

        return $this->agreedRenders($this->certainFirst($this->findings));
    }

    /** @return list<Finding> */
    public function closure(FunctionLike $closure, string $file, string $class = ''): array
    {
        $this->reset($class, $file);
        // Written inside a class, the closure sees its `$this`.
        $this->properties = $class === '' ? [] : $this->propertiesOf($class);
        $this->body($closure);

        return $this->agreedRenders($this->certainFirst($this->findings));
    }

    /** @return array{file: string, node: Stmt\ClassMethod, scope: string}|null the method, own, from a trait or inherited, and the class it is part of */
    public function find(string $class, string $method): ?array
    {
        for ($depth = 0; $depth < 6; $depth++) {
            $found = $this->locator->declaration($class);
            if ($found === null) {
                return null;
            }
            $node = $found['node']->getMethod($method);
            if ($node !== null) {
                return ['file' => $found['file'], 'node' => $node, 'scope' => $class];
            }
            foreach ($found['node']->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $declared = $this->locator->declaration($trait->toString());
                    if (($node = $declared['node'] ?? null) !== null && ($node = $node->getMethod($method)) !== null) {
                        return ['file' => $declared['file'], 'node' => $node, 'scope' => $class];
                    }
                }
            }
            if (! $found['node'] instanceof Stmt\Class_ || $found['node']->extends === null) {
                return null;
            }
            $class = $found['node']->extends->toString();
        }

        return null;
    }

    private function reset(string $class, string $file): void
    {
        $this->findings = [];
        $this->locals = $this->properties = $this->helpers = $this->values = [];
        $this->fates = new WeakMap;
        $this->builders = new WeakMap;
        $this->walked = new WeakMap;
        $this->stringified = new WeakMap;
        $this->inner = $this->current = null;
        $this->inSubquery = false;
        $this->class = $this->self = $class;
        $this->file = $file;
    }

    /** @param  array<string, array<string, mixed>>  $given  types the caller knows for parameters */
    private function body(FunctionLike $function, array $given = []): void
    {
        foreach ($function->getParams() as $param) {
            $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : null;
            if ($name === null) {
                continue;
            }
            unset($this->locals[$name]);
            $type = $this->typeName($param->type);
            if ($type === null) {
                continue;
            }
            $this->locals[$name] = ['class' => $type, 'via' => 'method-injection'];
        }
        $this->locals = $given + $this->locals;
        foreach ($function->getStmts() ?? [] as $stmt) {
            $this->walk($stmt);
        }
    }

    private function walk(Node $node): void
    {
        if ($node instanceof Stmt\ClassLike) {
            return; // an anonymous class is not part of this method
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            [$outer, $inSubquery] = [$this->locals, $this->inSubquery];
            $this->inSubquery = false;
            $this->body($node);
            [$this->locals, $this->inSubquery] = [$outer, $inSubquery];

            return;
        }
        if ($node instanceof Stmt\Return_ && $node->expr !== null) {
            $this->returns($node->expr);
        }
        if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $this->walk($node->expr);
            $this->remember($node->var->name, $node->expr);
            $type = $this->typeOf($node->expr);
            if ($type === null) {
                unset($this->locals[$node->var->name]);
            } else {
                $this->locals[$node->var->name] = $type;
            }

            return;
        }
        if ($node instanceof Expr\Cast\String_ || $node instanceof Expr\AssignOp\Concat) {
            $this->stringify($node->expr, ['fragment' => true]);
        }
        if ($node instanceof Expr\BinaryOp\Concat) {
            $this->stringify($node->left, ['fragment' => true]);
            $this->stringify($node->right, ['fragment' => true]);
        }
        // `$action(...)` on an injected invokable class runs its `__invoke`.
        if ($node instanceof Expr\FuncCall && $node->name instanceof Expr\Variable
            && ($type = $this->typeOf($node->name)) !== null) {
            $this->instanceChain($type, [['name' => '__invoke', 'args' => [], 'line' => $node->getStartLine(), 'function' => false]]);
        }
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\StaticCall || $node instanceof Expr\FuncCall) {
            [$root, $calls] = $this->flatten($node);
            $this->current = $node;
            $this->chain($root, $calls);
            if ($root instanceof Expr) {
                // `($a ? view('x') : view('y'))->render()`
                $this->stringify($root, $this->viewMeta($calls));
                $this->children($root);
            }
            foreach ($calls as $call) {
                foreach ($call['args'] as $arg) {
                    if (! isset($this->walked[$arg])) {
                        $this->walk($arg);
                    }
                }
            }

            return;
        }
        $this->children($node);
    }

    private function children(Node $node): void
    {
        foreach ($node->getSubNodeNames() as $name) {
            foreach (is_array($node->$name) ? $node->$name : [$node->$name] as $child) {
                if ($child instanceof Node) {
                    $this->walk($child);
                }
            }
        }
    }

    /**
     * `A::b()->c()` => root `Name A`, calls b, c. `f()->g()` => root null, calls f (function), g.
     * `$x->y()` => root `$x`, calls y.
     *
     * @return array{0: Name|Expr|null, 1: list<array{name: string|null, args: list<Node\Arg>, line: int, function: bool}>}
     */
    private function flatten(Expr $expr): array
    {
        $calls = [];
        $call = static fn (?string $name, array $args, int $line, bool $function = false): array => compact('name', 'args', 'line', 'function');
        $args = static fn (Expr\CallLike $c): array => array_values(array_filter($c->args, static fn ($a): bool => $a instanceof Node\Arg));

        while ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) {
            $name = $expr->name instanceof Identifier ? $expr->name->toString() : null;
            array_unshift($calls, $call($name, $args($expr), $expr->name->getStartLine()));
            $expr = $expr->var;
        }
        if ($expr instanceof Expr\StaticCall) {
            $name = $expr->name instanceof Identifier ? $expr->name->toString() : null;
            array_unshift($calls, $call($name, $args($expr), $expr->name->getStartLine()));

            return [$expr->class, $calls];
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Name) {
            array_unshift($calls, $call($expr->name->getLast(), $args($expr), $expr->getStartLine(), true));

            return [null, $calls];
        }

        return [$expr, $calls];
    }

    /** @param  list<array{name: string|null, args: list<Node\Arg>, line: int, function: bool}>  $calls */
    private function chain(Name|Expr|null $root, array $calls): void
    {
        if ($calls === [] || $calls[0]['name'] === null) {
            return;
        }
        // `->notify()` is recognised by what is sent, so the receiver's type does not matter.
        if (! ($root instanceof Name && in_array($root->toString(), [self::FACADES.'Notification', 'Notification'], true))) {
            foreach ($calls as $position => $call) {
                if ($position > 0 || ! $call['function']) {
                    if (in_array(strtolower((string) $call['name']), self::NOTIFIES, true)) {
                        $this->sends($call['args'][0]->value ?? null, ClassKinds::NOTIFICATION, $call['line'], 'notify');
                    }
                }
            }
        }
        if ($root === null) {
            $this->functionChain($calls);
        } elseif ($root instanceof Name) {
            $this->staticChain($root->toString(), $calls);
        } elseif ($root instanceof Expr\Variable && $root->name === 'this') {
            $this->thisCall($calls[0]);
            $this->returnedChain($this->class, $calls);
        } elseif (($type = $this->typeOf($root)) !== null) {
            $this->instanceChain($type, $calls);
            $this->returnedChain($type['class'], $calls);
        } else {
            $this->sdkResource($root, $calls);
        }
    }

    /** `$this->factory->client()->get(...)`: the rest of the chain runs on what the method returns. */
    private function returnedChain(string $class, array $calls): void
    {
        if (count($calls) > 1 && ($type = $this->returned($class, (string) $calls[0]['name'])) !== null) {
            $this->instanceChain($type, array_slice($calls, 1));
        }
    }

    /** `$stripe->charges->create()`: the SDK client is under the property fetches. */
    private function sdkResource(Expr $root, array $calls): void
    {
        while ($root instanceof Expr\PropertyFetch) {
            $root = $root->var;
            $type = $this->typeOf($root);
            if ($type !== null) {
                if (SdkRegistry::client($type['class']) !== null) {
                    $this->instanceChain($type, $calls);
                }

                return;
            }
        }
    }

    private function functionChain(array $calls): void
    {
        $first = $calls[0];
        $second = $calls[1] ?? null;
        $function = strtolower($first['name']);
        $wrapper = $this->viewHelpers?->find($first['name']);

        match (true) {
            $function === 'view' && $first['args'] === [] && strtolower((string) ($second['name'] ?? '')) === 'first' => $this->rendersFirst($second, $this->viewMeta(array_slice($calls, 2))),
            $function === 'view' => $this->renders($first, $this->viewMeta(array_slice($calls, 1))),
            $this->inertia && $function === 'inertia' => $this->inertiaHelper($calls),
            $function === 'to_route' => $this->redirects($first),
            $function === 'redirect' && $second !== null && $second['name'] === 'route' => $this->redirects($second),
            $function === 'response' && $second !== null && $second['name'] === 'view' => $this->renders($second),
            $function === 'event' => $this->dispatchesArgument($first, EdgeType::Dispatches, 'event', ['via' => 'event-helper']),
            in_array($function, ['dispatch', 'dispatch_sync'], true) => $this->dispatchesArgument($first, EdgeType::Dispatches, 'job'),
            $wrapper !== null => $this->wrapperRenders($first, $wrapper, $this->viewMeta(array_slice($calls, 1))),
            default => null,
        };

        if (! in_array($function, ['app', 'resolve'], true)) {
            return;
        }
        // app(X::class)->m() and app()->make(X::class)->m()
        $class = ClassKinds::classConstant($first['args'][0]->value ?? null);
        $rest = array_slice($calls, 1);
        if ($class === null && $second !== null && in_array($second['name'], ['make', 'get'], true)) {
            $class = ClassKinds::classConstant($second['args'][0]->value ?? null);
            $rest = array_slice($calls, 2);
        }
        if ($class !== null && $rest !== [] && $rest[0]['name'] !== null) {
            $this->instanceChain(['class' => $class, 'via' => 'container'], $rest);
        }
    }

    private function staticChain(string $class, array $calls): void
    {
        $first = $calls[0];
        $method = strtolower($first['name']);

        if (in_array(strtolower($class), ['self', 'static', 'parent'], true)) {
            $this->helper($first['name']);

            return;
        }

        $facade = str_starts_with($class, self::FACADES) ? substr($class, strlen(self::FACADES)) : $class;
        switch ($facade) {
            case 'DB':
                if ($this->isDatabaseFacade($class)) {
                    $this->databaseChain($calls, null);
                }

                return;
            case 'Http':
                $this->http($calls);

                return;
            case 'Storage':
                $this->storage($calls);

                return;
            case 'View':
                if ($method === 'make') {
                    $this->renders($first, $this->viewMeta(array_slice($calls, 1)));
                } elseif ($method === 'first') {
                    $this->rendersFirst($first, $this->viewMeta(array_slice($calls, 1)));
                }

                return;
            case PropReader::FACADE:
                if ($this->inertia) {
                    $this->inertiaFacade($calls);
                }

                return;
            case 'Redirect':
                if ($method === 'route') {
                    $this->redirects($first);
                }

                return;
            case 'Gate':
                // Gate::authorize(...) and Gate::forUser($u)->authorize(...)
                foreach ($calls as $call) {
                    if (in_array(strtolower((string) $call['name']), self::GATE_CHECKS, true)) {
                        $this->authorizes($call);
                    }
                }

                return;
            case 'Event':
                if ($method === 'dispatch') {
                    $this->dispatchesArgument($first, EdgeType::Dispatches, 'event', ['via' => 'facade']);
                }

                return;
            case 'Notification':
                $this->notifications($calls);

                return;
            case 'Mail':
                // Mail::to($u)->cc($x)->send(new M), Mail::mailer('x')->to($u)->queue(new M)
                foreach ($calls as $call) {
                    $name = strtolower((string) $call['name']);
                    if (in_array($name, self::MAILS, true)) {
                        // `later($delay, new M)` takes the mailable second.
                        $this->sends($call['args'][$name === 'later' ? 1 : 0]->value ?? null, ClassKinds::MAILABLE, $call['line'], 'mail-facade');
                    }
                }

                return;
            case 'Bus':
                if (in_array($method, self::DISPATCHES, true)) {
                    $this->dispatchesArgument($first, EdgeType::Dispatches, 'job');
                }

                return;
        }

        if (($service = SdkRegistry::staticCall($class, $method)) !== null) {
            $this->sdk($service, $first['line']);

            return;
        }
        // Cashier::stripe()->customers->create()
        if ($class === 'Laravel\Cashier\Cashier' && $method === 'stripe' && count($calls) > 1) {
            $this->sdk('stripe', $first['line']);

            return;
        }

        $kind = $this->kinds->of($class);
        if (in_array($method, self::DISPATCHES, true) && in_array($kind, [ClassKinds::JOB, ClassKinds::EVENT], true)) {
            $this->dispatches($kind, $class, $first['line']);
        } elseif ($kind === ClassKinds::MODEL) {
            $this->query($class, $calls);
        } else {
            $this->call(['class' => $class, 'via' => 'static'], $first);
        }
    }

    /** `Notification::send($users, new X)` and `Notification::route(...)->notify(new X)`. */
    private function notifications(array $calls): void
    {
        foreach ($calls as $call) {
            $name = strtolower((string) $call['name']);
            if (in_array($name, ['send', 'sendnow'], true)) {
                $this->sends($call['args'][1]->value ?? null, ClassKinds::NOTIFICATION, $call['line'], 'notification-facade');
            } elseif (in_array($name, self::NOTIFIES, true)) {
                $this->sends($call['args'][0]->value ?? null, ClassKinds::NOTIFICATION, $call['line'], 'on-demand');
            }
        }
    }

    /** Only a class the app declares as that kind: anything else is not guessed. */
    private function sends(?Expr $argument, string $kind, int $line, string $via): void
    {
        while ($argument instanceof Expr\MethodCall) {
            $argument = $argument->var; // (new X)->locale('ar')
        }
        $class = $argument === null ? null : ($this->typeOf($argument)['class'] ?? $this->factoryClass($argument));
        if ($class !== null && $this->kinds->of($class) === $kind) {
            $this->add(EdgeType::Dispatches, $kind, $class, $line, ['via' => $via]);
        }
    }

    /** `X::paid($order)`, a named constructor: only when its return type says it gives an `X`. */
    private function factoryClass(Expr $expr): ?string
    {
        if (! $expr instanceof Expr\StaticCall || ! $expr->class instanceof Name || ! $expr->name instanceof Identifier) {
            return null;
        }
        $class = $expr->class->toString();
        $type = $this->find($class, $expr->name->toString())['node']->returnType ?? null;

        return $type instanceof Name && in_array(strtolower($type->toString()), ['self', 'static', strtolower($class)], true) ? $class : null;
    }

    private function instanceChain(array $type, array $calls): void
    {
        if (isset($type['query'])) {
            $this->builderChain($type['query'], $calls);
        } elseif (in_array($type['class'], DbQueries::CONNECTIONS, true)) {
            $this->databaseChain($calls, array_key_exists('connection', $type) ? $type['connection'] : null);
        } elseif (in_array($type['class'], self::HTTP_CLIENTS, true)) {
            $this->http($calls, $type['base'] ?? null);
        } elseif (SdkRegistry::isGuzzle($type['class'])) {
            $this->guzzle($calls[0], $type['base'] ?? null);
        } elseif (isset($type['disk'])) {
            $this->disk($type['disk'], $calls[0]);
        } elseif (($service = SdkRegistry::client($type['class'])) !== null) {
            if (! SdkRegistry::isLocal((string) $calls[0]['name'])) {
                $this->sdk($service, $calls[0]['line']);
            }
        } elseif ($this->kinds->of($type['class']) === ClassKinds::MODEL) {
            $this->modelCalls($type['class'], $calls);
        } else {
            $this->call($type, $calls[0]);
        }
    }

    /** The facade or its global alias: an app may have its own class of that name. */
    private function isDatabaseFacade(string $class): bool
    {
        return $class === DbQueries::FACADE || ($class === 'DB' && $this->locator->declaration($class) === null);
    }

    /**
     * A chain on the `DB` facade or a connection. The tables of a connection whose name cannot
     * be read get no id, so no edge.
     */
    private function databaseChain(array $calls, string|array|null $connection): void
    {
        [$connection, $calls] = $this->onConnection($connection, $calls);
        $start = strtolower((string) ($calls[0]['name'] ?? ''));
        if (($operation = DbQueries::rawOperation($start)) !== null) {
            $this->rawQuery($connection, $calls[0], $operation);

            return;
        }
        if ($start !== 'table' && $start !== 'query') {
            return;
        }
        $expr = $this->current;
        $query = $this->newQuery($connection, $calls[0]['line']);
        if ($start === 'table' && ($table = $calls[0]['args'][0] ?? null) !== null) {
            $name = $this->tableArgument($table->value);
            [$query['table'], $query['table_via'], $query['unread']] = [$name['table'] ?? null, $name['via'] ?? null, $name['reason'] ?? null];
            $query['named'] = true;
            $query = $this->builderArgs($query, [$table]);
        }
        // Walking a query given to `table()` moved on to that expression.
        $this->current = $expr;
        $this->builderChain($query, array_slice($calls, 1));
    }

    /**
     * `DB::select('...')` and the rest of that family. Only a plain literal is read, and its
     * operations are what the SQL says; `$operation`, from the method name, is for the rest.
     *
     * @param  array{name: string, args: list<Node\Arg>, line: int, function: bool}  $call
     */
    private function rawQuery(string|array|null $connection, array $call, string $operation): void
    {
        $sql = null;
        foreach ($call['args'] as $i => $arg) {
            if ($arg->name === null ? $i === 0 : $arg->name->toString() === 'query') {
                $sql = $arg;
            }
        }
        if ($sql === null) {
            return;
        }
        $text = $sql->unpack ? null : $this->literal($sql->value);
        $read = $text === null ? null : RawSql::read($text);
        // DDL and the like: no table is read or written.
        if ($read !== null && $read['operation'] === null) {
            return;
        }
        $operation = $read['operation'] ?? $operation;
        $edge = $operation === 'select' ? EdgeType::Reads : EdgeType::Writes;
        if (is_array($connection) || $read === null) {
            $this->unread($edge, is_array($connection) ? $connection['unread'] : 'raw-sql', $operation, $this->file, $call['line'], Confidence::Certain);

            return;
        }
        // A statement can write one table and read others: each has its own operation.
        foreach ($read['tables'] as $table) {
            $name = $connection === null ? $table['table'] : "{$connection}.{$table['table']}";
            $this->queried(
                $table['operation'] === 'select' ? EdgeType::Reads : EdgeType::Writes, $name, 'literal', $call['name'],
                $table['operation'], $table['role'], $this->file, $call['line'], Confidence::Certain, 'raw-sql',
            );
        }
    }

    /** @return array<string, mixed> a builder nothing has been added to */
    private function newQuery(string|array|null $connection, int $line, bool $nested = false): array
    {
        return [
            'connection' => $connection, 'table' => null, 'table_via' => null, 'unread' => null, 'named' => false,
            'method' => null, 'line' => $line, 'reads' => [], 'nested' => $nested,
        ];
    }

    /** @return array{0: string|array{unread: string}|null, 1: list<array<string, mixed>>} the connection named by leading `connection()` calls */
    private function onConnection(string|array|null $connection, array $calls): array
    {
        while (strtolower((string) ($calls[0]['name'] ?? '')) === 'connection') {
            $name = $calls[0]['args'][0]->value ?? null;
            $isNull = $name instanceof Expr\ConstFetch && $name->name->toLowerString() === 'null';
            $connection = $name === null || $isNull ? null : ($this->literal($name) ?? ['unread' => $this->reason($name)]);
            $calls = array_slice($calls, 1);
        }

        return [$connection, $calls];
    }

    /**
     * Follows a builder to the call that runs it. One that is not run is returned (the caller
     * runs it), part of another query, or kept: in a variable it can still run later.
     */
    private function builderChain(array $query, array $calls): void
    {
        $expr = $this->current;
        $ran = $stopped = false;
        foreach ($calls as $call) {
            $name = $call['name'];
            if ($name === null || DbQueries::stops($name)) {
                $stopped = true;
                break;
            }
            $operation = DbQueries::operation($name);
            if (strtolower($name) !== 'clone' && $query['method'] === null) {
                [$query['method'], $query['line']] = [$name, $call['line']];
            }
            if ($operation !== null) {
                [$edge, $verb] = $operation;
                // A write takes queries as values; a read's closures get rows, not a builder.
                if ($edge === EdgeType::Writes) {
                    $query = $this->builderArgs($query, $call['args']);
                    $method = $name;
                    $line = $call['line'];
                } else {
                    [$method, $line] = [$query['method'], $query['line']];
                }
                $this->runs($query, $edge, $verb, $method, $line);
                $ran = true;
                break;
            }
            if ((DbQueries::isJoin($name) || strtolower($name) === 'from') && ($argument = $call['args'][0]->value ?? null) !== null) {
                $query['named'] = true;
                if (($table = $this->tableArgument($argument)) !== null) {
                    $role = strtolower($name) === 'from' && $query['nested'] ? 'subquery' : 'join';
                    $query = $this->alsoReads($query, $table, $role, $name, $call['line']);
                }
            }
            if (strtolower($name) !== 'afterquery') {
                $query = $this->builderArgs($query, $call['args']);
            }
        }

        // The parameter of a closure adds to the query the closure was given to.
        if ($query['nested']) {
            $this->inner = [...($this->inner ?? []), ...$query['reads']];

            return;
        }
        if ($ran || $stopped || $expr === null) {
            return;
        }
        $fate = $this->fates[$expr] ?? null;
        if ($fate !== null) {
            $this->leaves($query, $fate);

            return;
        }
        $type = ['class' => DbQueries::BUILDER, 'via' => 'query-builder', 'query' => $query];
        $this->builders[$expr] = $type;
        // `$query->join(...)` as a statement changes the builder it is called on.
        $root = $this->flatten($expr)[0];
        if ($root instanceof Expr\Variable && is_string($root->name) && isset($this->locals[$root->name]['query'])) {
            $this->locals[$root->name] = $type;
        }
    }

    /** `return ...`: from a closure given to a builder method it stays part of that query. */
    private function returns(Expr $expr): void
    {
        $fate = $this->inSubquery ? 'subquery' : 'returned';
        $this->fates[$expr] = $fate;
        if (($expr instanceof Expr\Variable || $expr instanceof Expr\Clone_)
            && ($query = $this->typeOf($expr)['query'] ?? null) !== null && ! $query['nested']) {
            $this->leaves($query, $fate);
        }
    }

    /** A builder that is not run here: returned to a caller, or given to another query. */
    private function leaves(array $query, string $fate): void
    {
        if ($fate === 'returned') {
            $this->runs($query, EdgeType::Reads, 'unknown', $query['method'] ?? 'table', $query['line'], Confidence::Inferred);

            return;
        }
        $method = $query['method'] ?? 'table';
        if (is_array($query['connection'])) {
            if ($query['named']) {
                array_unshift($query['reads'], $this->read(null, $query['connection']['unread'], null, 'subquery', $method, $query['line']));
            }
        } elseif ($query['table'] !== null || $query['unread'] !== null) {
            $own = ['table' => $query['table'], 'via' => $query['table_via'], 'reason' => $query['unread']];
            $query = $this->alsoReads($query, $own, 'subquery', $method, $query['line'], true);
        }
        $this->inner = [...($this->inner ?? []), ...$query['reads']];
    }

    /**
     * The arguments of a builder method. A query written there, or in a closure given there, is
     * walked on its own, and what it reads is read when the outer query runs.
     *
     * @param  list<Node\Arg>  $args
     */
    private function builderArgs(array $query, array $args): array
    {
        $outer = $this->inner;
        $this->inner = [];
        foreach ($args as $arg) {
            $this->walked[$arg] = true;
            $this->builderValue($query, $arg->value);
        }
        $query['reads'] = [...$query['reads'], ...$this->inner];
        $this->inner = $outer;

        return $query;
    }

    private function builderValue(array $query, Expr $value): void
    {
        if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
            $param = $value->params[0]->var ?? null;
            $given = $param instanceof Expr\Variable && is_string($param->name)
                ? [$param->name => ['class' => DbQueries::BUILDER, 'via' => 'query-builder', 'query' => $this->newQuery($query['connection'], $value->getStartLine(), true)]]
                : [];
            [$locals, $inSubquery] = [$this->locals, $this->inSubquery];
            $this->inSubquery = true;
            $this->body($value, $given);
            [$this->locals, $this->inSubquery] = [$locals, $inSubquery];
        } elseif ($value instanceof Expr\Array_) {
            // `select(['last' => DB::table(...)])`
            foreach ($value->items as $item) {
                if ($item->key !== null) {
                    $this->walk($item->key);
                }
                $this->builderValue($query, $item->value);
            }
        } elseif (($value instanceof Expr\Variable || $value instanceof Expr\Clone_)
            && ($held = $this->typeOf($value)['query'] ?? null) !== null) {
            if (! $held['nested']) {
                $this->leaves($held, 'subquery');
            }
        } else {
            $this->fates[$value] = 'subquery';
            $this->walk($value);
        }
    }

    /**
     * A join or subquery table. On an unreadable connection it is not kept: the query's own
     * unresolved entry covers it.
     *
     * @param  array{table?: string|null, via?: string|null, reason?: string|null}  $table  as `tableArgument()` reads it
     * @param  bool  $first  the query's own table comes before what it joins
     */
    private function alsoReads(array $query, array $table, string $role, string $method, int $line, bool $first = false): array
    {
        if (is_array($query['connection'])) {
            return $query;
        }
        $name = $table['table'] ?? null;
        if ($name !== null && $query['connection'] !== null) {
            $name = $query['connection'].'.'.$name;
        }
        $read = $this->read($name, $table['reason'] ?? null, $table['via'] ?? null, $role, $method, $line);
        $query['reads'] = $first ? [$read, ...$query['reads']] : [...$query['reads'], $read];

        return $query;
    }

    /** @return array<string, mixed> one table a query reads besides the one it runs on */
    private function read(?string $table, ?string $reason, ?string $via, string $role, string $method, int $line): array
    {
        return ['table' => $table, 'reason' => $reason, 'via' => $via, 'role' => $role, 'method' => $method, 'line' => $line, 'file' => $this->file];
    }

    /** The edges of one query: its own table, then what it joins and its subqueries. */
    private function runs(array $query, EdgeType $edge, string $operation, string $method, int $line, Confidence $confidence = Confidence::Certain): void
    {
        $own = null;
        if (is_array($query['connection'])) {
            if ($query['named']) {
                $this->unread($edge, $query['connection']['unread'], $operation, $this->file, $line, $confidence);
            }
        } elseif ($query['table'] !== null) {
            $own = ($query['connection'] === null ? '' : $query['connection'].'.').$query['table'];
            $this->queried($edge, $own, $query['table_via'], $method, $operation, 'target', $this->file, $line, $confidence);
        } elseif ($query['unread'] !== null) {
            $this->unread($edge, $query['unread'], $operation, $this->file, $line, $confidence);
        }
        foreach ($query['reads'] as $read) {
            // With no `table()`, `from()` names what a write changes: not a read, and not a `table()` write.
            $written = $edge === EdgeType::Writes && $query['table'] === null && $read['role'] === 'join' && strcasecmp($read['method'], 'from') === 0;
            if ($read['table'] === null) {
                $this->unread($written ? $edge : EdgeType::Reads, $read['reason'], $written ? $operation : 'select', $read['file'], $read['line'], $confidence);

                continue;
            }
            // A table joined to itself is one edge, the target's.
            if ($written || ($edge === EdgeType::Reads && $read['table'] === $own && $read['method'] === $method)) {
                continue;
            }
            $this->queried(EdgeType::Reads, $read['table'], $read['via'], $read['method'], 'select', $read['role'], $read['file'], $read['line'], $confidence);
        }
    }

    private function queried(EdgeType $edge, string $table, string $tableVia, string $method, string $operation, string $role, string $file, int $line, Confidence $confidence, string $via = 'query-builder'): void
    {
        $this->findings[] = new Finding($edge, "table:{$table}", $table, $file, $line, [
            'method' => $method, 'operation' => $operation, 'via' => $via, 'table_via' => $tableVia, 'role' => $role,
        ], $confidence);
    }

    private function unread(EdgeType $edge, string $reason, string $operation, string $file, int $line, Confidence $confidence): void
    {
        $this->findings[] = new Finding($edge, '', '', $file, $line, ['operation' => $operation, 'reason' => $reason], $confidence, unresolved: true);
    }

    /**
     * The table an argument of `table()`, `from()` or a join names: a literal or a constant of
     * the app holding one. Null when there is nothing to say: a subquery, or a literal that is
     * not a plain table name.
     *
     * @return array{table: string, via: string}|array{reason: string}|null
     */
    private function tableArgument(Expr $expr): ?array
    {
        $via = 'literal';
        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Name
            && $expr->name instanceof Identifier && $expr->name->toLowerString() !== 'class') {
            $value = $this->constant($expr->class, $expr->name->toString());
            if ($value === null) {
                return ['reason' => 'expression'];
            }
            [$expr, $via] = [new Scalar\String_($value), 'constant'];
        }
        if ($expr instanceof Scalar\String_) {
            $table = DbQueries::tableName($expr);

            return $table === null ? null : ['table' => $table, 'via' => $via];
        }

        return $this->isSubquery($expr) ? null : ['reason' => $this->reason($expr)];
    }

    /** A query given where a table goes: it is walked on its own. */
    private function isSubquery(Expr $expr): bool
    {
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            return true;
        }
        if ($expr instanceof Expr\Variable || $expr instanceof Expr\Clone_) {
            return isset($this->typeOf($expr)['query']);
        }
        if (! $expr instanceof Expr\MethodCall && ! $expr instanceof Expr\StaticCall) {
            return false;
        }
        [$root, $calls] = $this->flatten($expr);
        if ($root instanceof Name) {
            if ($this->kinds->of($root->toString()) === ClassKinds::MODEL) {
                return true;
            }
            $database = $this->isDatabaseFacade($root->toString());
        } else {
            $type = $root === null ? null : $this->typeOf($root);
            if (isset($type['query'])) {
                return true;
            }
            $database = in_array($type['class'] ?? null, DbQueries::CONNECTIONS, true);
        }

        return $database && array_filter($calls, static fn (array $call): bool => in_array(strtolower((string) $call['name']), ['table', 'query'], true)) !== [];
    }

    /** Why a name that is not a literal cannot be read (ADR 0038). */
    private function reason(Expr $expr): string
    {
        while ($expr instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        if ($expr instanceof Expr\Variable) {
            return 'variable';
        }
        if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch || $expr instanceof Expr\StaticPropertyFetch) {
            return 'property';
        }
        [$root, $calls] = $expr instanceof Expr\CallLike ? $this->flatten($expr) : [false, []];
        $config = $root === null && in_array(strtolower((string) ($calls[0]['name'] ?? '')), ['config', 'env'], true);
        $facade = $root instanceof Name && in_array($root->toString(), [self::FACADES.'Config', 'Config'], true);

        return $config || $facade ? 'config' : 'expression';
    }

    /** The literal a class constant of the app holds; null when it cannot be read for sure. */
    private function constant(Name $class, string $name): ?string
    {
        $written = strtolower($class->toString());
        $of = match ($written) {
            'self' => $this->self,
            'static' => $this->class,
            'parent' => (string) $this->parentOf($this->self),
            default => $class->toString(),
        };
        // A subclass may be the object that runs, with its own value.
        if ($of === '' || ($written === 'static' && $this->redeclared($of, $name))) {
            return null;
        }
        $value = $this->declaredConstant($of, $name);

        return $value instanceof Scalar\String_ ? $value->value : null;
    }

    private function parentOf(string $class): ?string
    {
        $node = $class === '' ? null : ($this->locator->declaration($class)['node'] ?? null);

        return $node instanceof Stmt\Class_ ? $node->extends?->toString() : null;
    }

    /** The value expression where the app declares the constant: own, trait, parent or interface. */
    private function declaredConstant(string $class, string $name, int $depth = 0): ?Expr
    {
        $node = $depth > 8 ? null : ($this->locator->declaration($class)['node'] ?? null);
        if ($node === null) {
            return null;
        }
        if (($value = $this->ownConstant($node, $name)) !== null) {
            return $value;
        }
        $from = [];
        foreach ($node->getTraitUses() as $use) {
            array_push($from, ...$use->traits);
        }
        if ($node instanceof Stmt\Class_) {
            array_push($from, ...array_filter([$node->extends]), ...$node->implements);
        } elseif ($node instanceof Stmt\Interface_) {
            array_push($from, ...$node->extends);
        } elseif ($node instanceof Stmt\Enum_) {
            array_push($from, ...$node->implements);
        }
        foreach ($from as $next) {
            if (($value = $this->declaredConstant($next->toString(), $name, $depth + 1)) !== null) {
                return $value;
            }
        }

        return null;
    }

    private function ownConstant(Stmt\ClassLike $node, string $name): ?Expr
    {
        foreach ($node->getConstants() as $constants) {
            foreach ($constants->consts as $constant) {
                if ($constant->name->toString() === $name) {
                    return $constant->value;
                }
            }
        }

        return null;
    }

    /** Whether a class of the app that extends `$class` gives the constant another value. */
    private function redeclared(string $class, string $name): bool
    {
        if ($this->children === null) {
            $this->children = [];
            foreach ($this->files?->app() ?? [] as $file) {
                if (! str_contains($this->files->read($file), 'extends')) {
                    continue;
                }
                foreach ((new NodeFinder)->findInstanceOf($this->files->stmts($file), Stmt\Class_::class) as $node) {
                    if ($node->extends !== null && $node->namespacedName !== null) {
                        $this->children[strtolower($node->extends->toString())][] = $node->namespacedName->toString();
                    }
                }
            }
        }
        $queue = $this->children[strtolower($class)] ?? [];
        $seen = [];
        while (($child = array_pop($queue)) !== null) {
            if (isset($seen[strtolower($child)])) {
                continue;
            }
            $seen[strtolower($child)] = true;
            $node = $this->locator->declaration($child)['node'] ?? null;
            if ($node !== null && $this->ownConstant($node, $name) !== null) {
                return true;
            }
            array_push($queue, ...$this->children[strtolower($child)] ?? []);
        }

        return false;
    }

    /**
     * A builder both returned and run by one method is read for certain: the guess is dropped,
     * or it would give the merged edge its `unknown` operation.
     *
     * @param  list<Finding>  $findings
     * @return list<Finding>
     */
    private function certainFirst(array $findings): array
    {
        $key = static fn (Finding $f): string => "{$f->type->value}|{$f->target}|{$f->meta['method']}";
        $certain = [];
        foreach ($findings as $finding) {
            if (! $finding->unresolved && isset($finding->meta['operation']) && $finding->confidence === Confidence::Certain) {
                $certain[$key($finding)] = true;
            }
        }

        return array_values(array_filter($findings, static fn (Finding $f): bool => $f->unresolved || ! isset($f->meta['operation'])
            || $f->confidence === Confidence::Certain || ! isset($certain[$key($f)])));
    }

    private function thisCall(array $call): void
    {
        match (true) {
            $call['name'] === 'authorize' && $this->find($this->class, 'authorize') === null => $this->authorizes($call),
            $call['name'] === 'dispatch' && $this->find($this->class, 'dispatch') === null => $this->dispatchesArgument($call, EdgeType::Dispatches, 'job'),
            default => $this->helper($call['name']),
        };
    }

    private function helper(string $method): void
    {
        if ($this->class === '' || isset($this->helpers[strtolower($method)])) {
            return;
        }
        $found = $this->find($this->class, $method);
        if ($found === null) {
            return;
        }
        $this->helpers[strtolower($method)] = true;
        [$locals, $file, $inner, $inSubquery, $self] = [$this->locals, $this->file, $this->inner, $this->inSubquery, $this->self];
        $this->self = $found['scope'];
        $this->locals = [];
        $this->file = $found['file'];
        $this->inner = null;
        $this->inSubquery = false;
        $this->body($found['node']);
        [$this->locals, $this->file, $this->inner, $this->inSubquery, $this->self] = [$locals, $file, $inner, $inSubquery, $self];
    }

    private function call(array $type, array $call): void
    {
        $kind = $this->kinds->of($type['class']);
        if (! in_array($kind, [ClassKinds::SERVICE, ClassKinds::CONTRACT], true)) {
            return;
        }
        $this->add(
            EdgeType::Calls, 'service', $type['class'], $call['line'],
            ['method' => $call['name'], 'via' => $type['via']],
            nodeMeta: $kind === ClassKinds::CONTRACT ? ['interface' => true] : [],
            follow: [$type['class'], $call['name']],
        );
    }

    /** A chain that starts at the model class. */
    private function query(string $model, array $calls): void
    {
        $first = $calls[0]['name'];
        $write = null;
        $one = false;
        foreach ($calls as $position => $call) {
            $name = (string) $call['name'];
            if (EloquentMethods::isWrite($name)) {
                $write = $call;
                break;
            }
            // After one model comes back, anything unlisted is a relation or the model's own method.
            if (($one && ! EloquentMethods::isInstanceRead($name)) || EloquentMethods::endsChain($name)) {
                break;
            }
            $one = $one || EloquentMethods::returnsOneModel($name);
        }

        if ($write !== null) {
            $this->add(EdgeType::Writes, 'model', $model, $write['line'], ['method' => $write['name']]);
        } elseif (EloquentMethods::isRead($first) || $this->find($model, 'scope'.ucfirst($first)) !== null) {
            $this->add(EdgeType::Reads, 'model', $model, $calls[0]['line'], ['method' => $first]);
        } elseif (! EloquentMethods::isNeutral($first)) {
            $this->add(EdgeType::Reads, 'model', $model, $calls[0]['line'], ['method' => $first, 'via' => 'unknown-method'], Confidence::Inferred);
        }
    }

    /** Calls on a model instance: only the method names that clearly hit the database. */
    private function modelCalls(string $model, array $calls): void
    {
        $name = (string) $calls[0]['name'];
        if (EloquentMethods::isWrite($name)) {
            $this->add(EdgeType::Writes, 'model', $model, $calls[0]['line'], ['method' => $name]);
        } elseif (EloquentMethods::isInstanceRead($name)) {
            $this->add(EdgeType::Reads, 'model', $model, $calls[0]['line'], ['method' => $name]);
        }
    }

    /** @param  array<string, mixed>  $meta */
    private function renders(array $call, array $meta = []): void
    {
        $view = $this->literal($call['args'][0]->value ?? null);
        if ($view === null || $view === '') {
            return;
        }
        $view = str_replace('/', '.', $view);
        $this->findings[] = new Finding(EdgeType::Renders, "page:{$view}", $view, $this->file, $call['line'], $meta);
    }

    /**
     * `view()->first(['a', 'b'])`: which one is shown is known at run time only, so each view of the list
     * that the app has is `inferred`, as for `@componentFirst`.
     *
     * @param  array<string, mixed>  $meta
     */
    private function rendersFirst(array $call, array $meta): void
    {
        $list = $call['args'][0]->value ?? null;
        if (! $list instanceof Expr\Array_) {
            return;
        }
        $this->views ??= $this->files?->viewNames() ?? [];
        foreach ($list->items as $item) {
            $view = str_replace('/', '.', (string) $this->literal($item?->value));
            if (isset($this->views[$view])) {
                $this->findings[] = new Finding(
                    EdgeType::Renders, "page:{$view}", $view, $this->file, $call['line'],
                    ['via' => 'view()->first', ...$meta], Confidence::Inferred,
                );
            }
        }
    }

    /**
     * `shopView('orders.index')` where the app's `shopView()` is `view('panel.' . $name)`. Only a literal name is read.
     * One plain `return view('<literal>' . $name)` is `certain`; any other wrapper is a reading of app code.
     *
     * @param  array<string, mixed>  $meta
     */
    private function wrapperRenders(array $call, NameWrapper $wrapper, array $meta): void
    {
        $argument = $this->literal($call['args'][0]->value ?? null);
        $view = $argument === null ? null : $wrapper->name($argument);
        if ($view === null) {
            return;
        }
        $view = str_replace('/', '.', $view);
        $this->findings[] = new Finding(
            EdgeType::Renders, "page:{$view}", $view, $this->file, $call['line'],
            ['via' => "helper:{$wrapper->function}", ...$meta], $wrapper->plain ? Confidence::Certain : Confidence::Inferred,
        );
    }

    /**
     * The `renders` meta of a view expression (ADR 0037): from the methods called on it, or else from what
     * the code around it does with it. A call that is not known to hand the view back ends the reading.
     *
     * @param  list<array{name: string|null, args: list<Node\Arg>, line: int, function: bool}>  $calls  the calls on the view
     * @return array<string, mixed>
     */
    private function viewMeta(array $calls): array
    {
        foreach ($calls as $call) {
            $name = strtolower((string) $call['name']);
            if (in_array($name, self::TO_STRING, true)) {
                $fragment = $name === 'fragment' ? (string) $this->literal($call['args'][0]->value ?? null) : '';

                return ['fragment' => true, ...($fragment === '' ? [] : ['blade_fragment' => $fragment])];
            }
            // `fragmentIf()` lands here too: with a false condition it gives the whole view.
            if ($name !== 'nest' && ! str_starts_with($name, 'with')) {
                return [];
            }
        }

        return $this->current === null ? [] : $this->stringified[$this->current] ?? [];
    }

    /**
     * Notes what happens to the value of an expression, on the calls that may give it.
     *
     * @param  array<string, mixed>  $meta
     */
    private function stringify(Expr $expr, array $meta): void
    {
        if ($meta === []) {
            return;
        }
        if ($expr instanceof Expr\Ternary) {
            $this->stringify($expr->if ?? $expr->cond, $meta);
            $this->stringify($expr->else, $meta);
        } elseif ($expr instanceof Expr\BinaryOp\Coalesce) {
            $this->stringify($expr->left, $meta);
            $this->stringify($expr->right, $meta);
        } else {
            $this->stringified[$expr] = $meta;
        }
    }

    /**
     * One edge stands for every render of a view by one method, so it only says what they all do: `fragment`,
     * `blade_fragment` and `via: view()->first` are dropped where another render of that view differs.
     *
     * @param  list<Finding>  $findings
     * @return list<Finding>
     */
    private function agreedRenders(array $findings): array
    {
        $said = static fn (Finding $f): array => [
            'fragment' => $f->meta['fragment'] ?? null,
            'blade_fragment' => $f->meta['blade_fragment'] ?? null,
            'via' => ($f->meta['via'] ?? null) === 'view()->first' ? 'view()->first' : null,
        ];
        $agreed = [];
        foreach ($findings as $finding) {
            if ($finding->type !== EdgeType::Renders) {
                continue;
            }
            $agreed[$finding->target] ??= $said($finding);
            foreach ($said($finding) as $key => $value) {
                if ($agreed[$finding->target][$key] !== $value) {
                    $agreed[$finding->target][$key] = null;
                }
            }
        }

        return array_map(static function (Finding $finding) use ($agreed, $said): Finding {
            if ($finding->type !== EdgeType::Renders) {
                return $finding;
            }
            $drop = array_filter($said($finding), static fn (mixed $value, string $key): bool => $value !== null && $agreed[$finding->target][$key] === null, ARRAY_FILTER_USE_BOTH);

            return $drop === [] ? $finding : new Finding(
                $finding->type, $finding->target, $finding->label, $finding->file, $finding->line,
                array_diff_key($finding->meta, $drop), $finding->confidence,
            );
        }, $findings);
    }

    /** `inertia('Page', [...])`, `inertia()->render(...)` and `inertia()->location(...)`. */
    private function inertiaHelper(array $calls): void
    {
        $first = $calls[0];
        if ($first['args'] !== []) {
            $this->inertiaRender($first, $calls, 'inertia()');

            return;
        }
        $second = $calls[1] ?? null;
        match (strtolower((string) ($second['name'] ?? ''))) {
            'render' => $this->inertiaRender($second, $calls, 'inertia()'),
            'location' => $this->inertiaLocation($second),
            default => null,
        };
    }

    /** `Inertia::render('Page', [...])` and `Inertia::location(route('x'))`. */
    private function inertiaFacade(array $calls): void
    {
        match (strtolower((string) $calls[0]['name'])) {
            'render' => $this->inertiaRender($calls[0], $calls, 'Inertia::render'),
            'location' => $this->inertiaLocation($calls[0]),
            default => null,
        };
    }

    /**
     * A page name that is a literal. The props are the keys of a literal array; `->with()` adds
     * some this does not read, so the list is then not complete.
     *
     * @param  list<array<string, mixed>>  $chain
     */
    private function inertiaRender(array $call, array $chain, string $via): void
    {
        $component = $this->literal($call['args'][0]->value ?? null);
        if ($component === null || $component === '') {
            return;
        }
        $props = PropReader::read($call['args'][1] ?? null);
        $with = array_filter($chain, static fn (array $c): bool => strtolower((string) $c['name']) === 'with') !== [];

        $this->findings[] = new Finding(
            EdgeType::Renders, "page:inertia::{$component}", $component, $this->file, $call['line'],
            PropReader::meta($via, $props, ! $with),
        );
    }

    /** Only `Inertia::location(route('name'))` names a route; a URL string is not followed. */
    private function inertiaLocation(array $call): void
    {
        $target = $call['args'][0]->value ?? null;
        if (! $target instanceof Expr\FuncCall || ! $target->name instanceof Name || strtolower($target->name->toString()) !== 'route') {
            return;
        }
        $this->redirects(['args' => $target->args, 'line' => $target->getStartLine()], ['via' => 'Inertia::location']);
    }

    /**
     * The target is `route:?:<name>`; the extractor swaps in the real route.
     *
     * @param  array<string, mixed>  $meta
     */
    private function redirects(array $call, array $meta = []): void
    {
        $name = $this->literal($call['args'][0]->value ?? null);
        if ($name === null || $name === '') {
            return;
        }
        $this->findings[] = new Finding(EdgeType::NavigatesTo, "route:?:{$name}", $name, $this->file, $call['line'], $meta);
    }

    private function authorizes(array $call): void
    {
        $ability = $this->literal($call['args'][0]->value ?? null);
        $subject = $call['args'][1]->value ?? null;
        if ($subject instanceof Expr\Array_) {
            $subject = $subject->items[0]->value ?? null;
        }
        if ($ability === null || $subject === null) {
            return;
        }
        $model = ClassKinds::classConstant($subject) ?? $this->typeOf($subject)['class'] ?? null;
        $policy = $model === null ? null : $this->kinds->policyFor($model);
        if ($policy !== null) {
            $this->add(EdgeType::AuthorizedBy, 'policy', $policy['class'], $call['line'], ['ability' => $ability, 'via' => $policy['via']]);
        }
    }

    /** `event(new X)`, `dispatch(new Job)`: the argument names the class. */
    private function dispatchesArgument(array $call, EdgeType $edge, string $kind, array $meta = []): void
    {
        $argument = $call['args'][0]->value ?? null;
        while ($argument instanceof Expr\MethodCall) {
            $argument = $argument->var; // (new Job)->onQueue('x')
        }
        $class = $argument === null ? null : ($this->typeOf($argument)['class'] ?? null);
        if ($class !== null) {
            $this->dispatches($kind, $class, $call['line'], $meta);
        }
    }

    private function dispatches(string $kind, string $class, int $line, array $meta = []): void
    {
        if ($kind === ClassKinds::JOB) {
            $meta = ['method' => 'handle'];
        }
        $this->add(EdgeType::Dispatches, $kind, $class, $line, $meta);
    }

    private function http(array $calls, ?Expr $base = null): void
    {
        foreach ($calls as $call) {
            $verb = strtolower((string) $call['name']);
            if (in_array($verb, self::HTTP_VERBS, true)) {
                $this->request($verb, $call['args'][0]->value ?? null, $base, $call['line']);

                return;
            }
            $base = $this->baseAfter($call, $base);
        }
    }

    /** `->baseUrl(x)` and `->withOptions(['base_uri' => x])` set where relative paths go. */
    private function baseAfter(array $call, ?Expr $base): ?Expr
    {
        $argument = $call['args'][0]->value ?? null;

        return match (strtolower((string) $call['name'])) {
            'baseurl' => $argument,
            'withoptions' => $this->option($argument, 'base_uri') ?? $base,
            default => $base,
        };
    }

    private function option(?Expr $options, string $name): ?Expr
    {
        foreach ($options instanceof Expr\Array_ ? $options->items : [] as $item) {
            if ($this->literal($item->key) === $name) {
                return $item->value;
            }
        }

        return null;
    }

    private function guzzle(array $call, ?Expr $base): void
    {
        $method = preg_replace('/async$/', '', strtolower((string) $call['name']));
        if (in_array($method, self::HTTP_VERBS, true)) {
            $this->request($method, $call['args'][0]->value ?? null, $base, $call['line']);
        } elseif ($method === 'request') {
            $verb = $this->literal($call['args'][0]->value ?? null);
            $this->request($verb, $call['args'][1]->value ?? null, $base, $call['line']);
        }
    }

    private function request(?string $verb, ?Expr $url, ?Expr $base, int $line): void
    {
        $target = $url === null ? null : ExternalTargets::resolve($url, $base, $this->valueOf(...));
        if ($target !== null) {
            $this->external($target['key'], $target['label'], $line, array_filter(['http_method' => strtoupper((string) $verb)]) + $target['meta'], $target['confidence']);
        }
    }

    private function storage(array $calls): void
    {
        $method = strtolower((string) $calls[0]['name']);
        if ($method === 'disk' || $method === 'cloud') {
            $disk = $method === 'disk' ? $this->literal($calls[0]['args'][0]->value ?? null) : $this->config->cloudDisk();
            $calls = array_slice($calls, 1);
        } else {
            $disk = $this->config->defaultDisk();
        }
        if ($disk !== null && $calls !== []) {
            $this->disk($disk, $calls[0]);
        }
    }

    private function disk(string $disk, array $call): void
    {
        if ($this->config->diskDriver($disk) === 's3' && in_array(strtolower((string) $call['name']), self::DISK_REQUESTS, true)) {
            $this->external('service:aws-s3', SdkRegistry::label('aws-s3'), $call['line'], ['disk' => $disk]);
        }
    }

    private function sdk(string $service, int $line): void
    {
        $this->external("service:{$service}", SdkRegistry::label($service), $line, ['via' => 'sdk']);
    }

    private function external(string $key, string $label, int $line, array $meta, Confidence $confidence = Confidence::Certain): void
    {
        $this->findings[] = new Finding(EdgeType::RequestsExternal, "external_api:{$key}", $label, $this->file, $line, $meta, $confidence);
    }

    private function remember(string $name, Expr $expr): void
    {
        $config = $expr instanceof Expr\FuncCall && $expr->name instanceof Name && in_array($expr->name->getLast(), ['config', 'env'], true);
        if ($config || $expr instanceof Scalar\String_) {
            $this->values[$name] = $expr;
        } else {
            unset($this->values[$name]);
        }
    }

    private function valueOf(Expr $expr): Expr
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->values[$expr->name] ?? $expr;
        }
        if ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->name instanceof Identifier) {
            return $this->values['this->'.$expr->name->toString()] ?? $expr;
        }

        return $expr;
    }

    /** @return array{class: string, via: string, base?: Expr|null}|null the client or interface a method returns */
    private function returned(string $class, string $method): ?array
    {
        $key = strtolower("{$class}@{$method}");
        if ($class === '' || isset($this->returning[$key]) || ($found = $this->find($class, $method)) === null) {
            return null;
        }
        $type = $this->typeName($found['node']->returnType);
        if ($type === null) {
            return null;
        }
        if (SdkRegistry::client($type) !== null || $this->kinds->of($type) === ClassKinds::CONTRACT) {
            return ['class' => $type, 'via' => 'return-type'];
        }
        if (! SdkRegistry::isGuzzle($type) && ! in_array($type, self::HTTP_CLIENTS, true)) {
            return null;
        }
        // The base URL is in what the factory returns.
        $this->returning[$key] = true;
        $base = null;
        foreach ($found['node']->stmts ?? [] as $stmt) {
            if ($stmt instanceof Stmt\Return_ && $stmt->expr !== null) {
                $base = $this->typeOf($stmt->expr)['base'] ?? null;
            }
        }
        unset($this->returning[$key]);

        return ['class' => $type, 'via' => 'return-type', 'base' => $base];
    }

    /** The type a `new` expression gives, with a Guzzle client's `base_uri`. */
    private function instance(Expr\New_ $new): ?array
    {
        if (! $new->class instanceof Name) {
            return null;
        }
        $type = ['class' => $new->class->toString(), 'via' => 'new'];
        if (SdkRegistry::isGuzzle($type['class'])) {
            $type['base'] = $this->option($new->getArgs()[0]->value ?? null, 'base_uri');
        }

        return $type;
    }

    /** `Http::baseUrl(x)`, `$request->withToken(t)`: a request that has not been sent yet. */
    private function pendingRequest(Name|Expr|null $root, array $calls): ?array
    {
        $type = $root instanceof Expr ? $this->typeOf($root) : null;
        $facade = $root instanceof Name && in_array($root->toString(), [self::FACADES.'Http', 'Http'], true);
        if (! $facade && ! in_array($type['class'] ?? null, self::HTTP_CLIENTS, true)) {
            return null;
        }
        $base = $type['base'] ?? null;
        foreach ($calls as $call) {
            if (in_array(strtolower((string) $call['name']), self::HTTP_VERBS, true)) {
                return null;
            }
            $base = $this->baseAfter($call, $base);
        }

        return ['class' => self::PENDING_REQUEST, 'via' => 'http', 'base' => $base];
    }

    /** @return array{class: string, via: string}|null */
    private function typeOf(Expr $expr): ?array
    {
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name) ? ($this->locals[$expr->name] ?? null) : null;
        }
        if ($expr instanceof Expr\PropertyFetch) {
            return $expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->name instanceof Identifier
                ? ($this->properties[$expr->name->toString()] ?? null)
                : null;
        }
        if ($expr instanceof Expr\New_) {
            return $this->instance($expr);
        }
        if ($expr instanceof Expr\Clone_) {
            return $this->typeOf($expr->expr);
        }
        if (isset($this->builders[$expr])) {
            return $this->builders[$expr];
        }
        if (! $expr instanceof Expr\FuncCall && ! $expr instanceof Expr\StaticCall && ! $expr instanceof Expr\MethodCall) {
            return null;
        }

        [$root, $calls] = $this->flatten($expr);
        if ($calls === []) {
            return null; // `$make()`: nothing names what it returns
        }
        if ($root === null && in_array($calls[0]['name'], ['app', 'resolve'], true) && count($calls) === 1) {
            $class = ClassKinds::classConstant($calls[0]['args'][0]->value ?? null);

            return $class === null ? null : ['class' => $class, 'via' => 'container'];
        }
        if (($request = $this->pendingRequest($root, $calls)) !== null) {
            return $request;
        }
        if (($connection = $this->connectionType($root, $calls)) !== null) {
            return $connection;
        }
        $last = (string) end($calls)['name'];
        if ($root instanceof Name && in_array($root->toString(), [self::FACADES.'Storage', 'Storage'], true)) {
            $disk = match (strtolower($last)) {
                'disk' => $this->literal(end($calls)['args'][0]->value ?? null),
                'cloud' => $this->config->cloudDisk(),
                default => null,
            };

            return $disk === null ? null : ['class' => 'Illuminate\Contracts\Filesystem\Filesystem', 'via' => 'storage', 'disk' => $disk];
        }
        // `$this->factory->make()`, `$this->client()`: a client built elsewhere.
        if ($root instanceof Expr && count($calls) === 1) {
            $owner = $root instanceof Expr\Variable && $root->name === 'this' ? $this->class : ($this->typeOf($root)['class'] ?? '');
            if (($client = $this->returned($owner, $last)) !== null) {
                return $client;
            }
        }
        // Model::create(...), Model::where(...)->first(): the variable holds that model.
        if ($root instanceof Name && $this->kinds->of($root->toString()) === ClassKinds::MODEL
            && EloquentMethods::returnsOneModel((string) end($calls)['name'])) {
            return ['class' => $root->toString(), 'via' => 'query'];
        }

        return null;
    }

    /** `DB::connection('x')` and `$db->connection('x')`, kept to run queries on later. */
    private function connectionType(Name|Expr|null $root, array $calls): ?array
    {
        $type = $root instanceof Expr ? $this->typeOf($root) : null;
        $facade = $root instanceof Name && $this->isDatabaseFacade($root->toString());
        if (! $facade && ! in_array($type['class'] ?? null, DbQueries::CONNECTIONS, true)) {
            return null;
        }
        [$connection, $rest] = $this->onConnection($type['connection'] ?? null, $calls);

        return $rest === [] ? ['class' => DbQueries::CONNECTIONS[0], 'via' => 'connection', 'connection' => $connection] : null;
    }

    /** @return array<string, array{class: string, via: string}> typed, promoted and constructor-assigned properties */
    private function propertiesOf(string $class): array
    {
        $found = $this->locator->declaration($class);
        if ($found === null || ! $found['node'] instanceof Stmt\Class_) {
            return [];
        }
        $node = $found['node'];
        $properties = $node->extends === null ? [] : $this->propertiesOf($node->extends->toString());

        foreach ($node->getProperties() as $property) {
            $type = $this->typeName($property->type);
            foreach ($property->props as $prop) {
                if ($prop->default !== null) {
                    $this->remember('this->'.$prop->name->toString(), $prop->default);
                }
                if ($type !== null) {
                    $properties[$prop->name->toString()] = ['class' => $type, 'via' => 'property'];
                }
            }
        }

        $constructor = $node->getMethod('__construct');
        if ($constructor === null) {
            return $properties;
        }
        $params = [];
        foreach ($constructor->params as $param) {
            $type = $this->typeName($param->type);
            if ($type === null || ! $param->var instanceof Expr\Variable || ! is_string($param->var->name)) {
                continue;
            }
            $params[$param->var->name] = $type;
            if ($param->flags !== 0) {
                $properties[$param->var->name] = ['class' => $type, 'via' => 'constructor-injection'];
            }
        }
        foreach ($constructor->stmts ?? [] as $stmt) {
            $assign = $stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign ? $stmt->expr : null;
            if ($assign === null || ! $assign->var instanceof Expr\PropertyFetch || ! $assign->var->name instanceof Identifier) {
                continue;
            }
            $name = $assign->var->name->toString();
            // `$this->db = $manager->connection('x')`: the declared type does not say which connection.
            if (in_array($properties[$name]['class'] ?? null, DbQueries::CONNECTIONS, true)
                && ! ($assign->expr instanceof Expr\Variable && isset($params[$assign->expr->name]))) {
                [$root, $calls] = $this->flatten($assign->expr);
                $source = $root instanceof Expr\Variable && is_string($root->name) ? ($params[$root->name] ?? null) : null;
                $facade = $root instanceof Name && $this->isDatabaseFacade($root->toString());
                [$connection, $rest] = $this->onConnection(null, $calls);
                $properties[$name]['connection'] = ($facade || in_array($source, DbQueries::CONNECTIONS, true)) && $rest === []
                    ? $connection : ['unread' => $this->reason($assign->expr)];

                continue;
            }
            if ($assign->expr instanceof Expr\Variable && is_string($assign->expr->name) && isset($params[$assign->expr->name])) {
                $properties[$name] = ['class' => $params[$assign->expr->name], 'via' => 'constructor-injection'];
            } elseif ($assign->expr instanceof Expr\New_ && $assign->expr->class instanceof Name) {
                $properties[$name] = $this->instance($assign->expr);
            } elseif (($request = $this->pendingRequest(...$this->flatten($assign->expr))) !== null) {
                $properties[$name] = $request;
            } else {
                $this->remember("this->{$name}", $assign->expr);
            }
        }

        return $properties;
    }

    /** A single class type (`?Foo` too); unions, intersections and built-ins are not one class. */
    public function typeName(?Node $type): ?string
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        return $type instanceof Name && ! $type->isSpecialClassName() ? $type->toString() : null;
    }

    private function literal(?Node $expr): ?string
    {
        return $expr instanceof Scalar\String_ ? $expr->value : null;
    }

    private function add(EdgeType $edge, string $type, string $class, int $line, array $meta = [], Confidence $confidence = Confidence::Certain, array $nodeMeta = [], ?array $follow = null): void
    {
        $this->findings[] = new Finding(
            $edge, "{$type}:{$class}", substr(strrchr('\\'.$class, '\\'), 1), $this->file, $line, $meta, $confidence, $nodeMeta, $follow,
        );
    }
}
