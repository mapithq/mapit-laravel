<?php

namespace Mapit\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * What a condition around a route file or route call asks about, decided by its syntax only, never by a
 * value (ADR 0034, amendment). A condition is never evaluated here.
 *
 * Kinds, in the order that decides a mixed condition: `request_host`, `console`, `env_config`, `other`.
 */
final class ConditionKind
{
    public const REQUEST_HOST = 'request_host';

    public const CONSOLE = 'console';

    public const ENV_CONFIG = 'env_config';

    public const OTHER = 'other';

    /** @var list<string> strongest first */
    public const ORDER = [self::REQUEST_HOST, self::CONSOLE, self::ENV_CONFIG, self::OTHER];

    private const REQUEST_FUNCTIONS = ['request'];

    private const CONSOLE_FUNCTIONS = ['php_sapi_name'];

    private const ENV_FUNCTIONS = ['env', 'config', 'getenv'];

    private const ENV_METHODS = ['environment', 'islocal', 'isproduction'];

    private const CONSOLE_METHODS = ['runninginconsole', 'runningunittests'];

    /** Functions that are neither a helper of the app nor worth following. */
    private const KNOWN_FUNCTIONS = ['request', 'url', 'app', 'env', 'config', 'getenv', 'php_sapi_name', 'auth', 'session', 'cache', 'now', 'in_array', 'str_contains', 'str_starts_with', 'str_ends_with', 'isset', 'empty', 'is_null', 'strtolower', 'strtoupper', 'count', 'defined', 'filter_var', 'parse_url'];

    /**
     * @param  (callable(string): ?Expr)|null  $helper  the one expression a helper function returns, when its body is a single `return`
     */
    public static function of(Expr $condition, ?callable $helper = null): string
    {
        $found = self::collect($condition, $helper, true);

        foreach (self::ORDER as $kind) {
            if (in_array($kind, $found, true)) {
                return $kind;
            }
        }

        return self::OTHER;
    }

    /** The strongest of several kinds. */
    public static function strongest(string ...$kinds): string
    {
        foreach (self::ORDER as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }

        return self::OTHER;
    }

    /**
     * @param  (callable(string): ?Expr)|null  $helper
     * @return list<string>
     */
    private static function collect(Expr $expr, ?callable $helper, bool $follow): array
    {
        $found = [];
        $nodes = (new NodeFinder)->find($expr, static fn (Node $n): bool => true);
        array_unshift($nodes, $expr);

        foreach ($nodes as $node) {
            $found = [...$found, ...self::classify($node, $helper, $follow)];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  (callable(string): ?Expr)|null  $helper
     * @return list<string>
     */
    private static function classify(Node $node, ?callable $helper, bool $follow): array
    {
        if ($node instanceof Expr\ArrayDimFetch && $node->var instanceof Expr\Variable && in_array($node->var->name, ['_SERVER', '_GET', '_POST', '_REQUEST'], true)) {
            return [self::REQUEST_HOST];
        }
        if ($node instanceof Expr\ArrayDimFetch && $node->var instanceof Expr\Variable && $node->var->name === '_ENV') {
            return [self::ENV_CONFIG];
        }
        // `$this->app['request']`, `app()['request']`
        if ($node instanceof Expr\ArrayDimFetch && $node->dim instanceof Node\Scalar\String_ && $node->dim->value === 'request'
            && (($node->var instanceof Expr\PropertyFetch && $node->var->name instanceof Node\Identifier && $node->var->name->toString() === 'app')
                || ($node->var instanceof Expr\FuncCall && $node->var->name instanceof Node\Name && $node->var->name->toLowerString() === 'app'))) {
            return [self::REQUEST_HOST];
        }
        if ($node instanceof Expr\ConstFetch && $node->name->toString() === 'PHP_SAPI') {
            return [self::CONSOLE];
        }
        if ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name) {
            $class = $node->class->getLast();
            $method = $node->name instanceof Node\Identifier ? strtolower($node->name->toString()) : '';

            return match (true) {
                $class === 'Request' => [self::REQUEST_HOST],
                $class === 'App' && in_array($method, self::ENV_METHODS, true) => [self::ENV_CONFIG],
                $class === 'App' && in_array($method, ['runninginconsole', 'runningunittests'], true) => [self::CONSOLE],
                $class === 'Config', $class === 'Env' => [self::ENV_CONFIG],
                default => [],
            };
        }
        if ($node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && $node->var->name === 'request') {
            return [self::REQUEST_HOST];
        }
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $method = $node->name instanceof Node\Identifier ? strtolower($node->name->toString()) : '';
            $root = $node->var;
            while ($root instanceof Expr\MethodCall || $root instanceof Expr\NullsafeMethodCall || $root instanceof Expr\PropertyFetch) {
                $root = $root->var;
            }
            $kinds = [];
            if ($root instanceof Expr\Variable && $root->name === 'request') {
                $kinds[] = self::REQUEST_HOST; // `$request->getHost()`
            }
            if ($root instanceof Expr\FuncCall && $root->name instanceof Node\Name && $root->name->toLowerString() === 'url') {
                $kinds[] = self::REQUEST_HOST; // `url()->current()`
            }
            if (in_array($method, ['runninginconsole', 'runningunittests'], true)) {
                $kinds[] = self::CONSOLE;
            }
            if (in_array($method, self::ENV_METHODS, true)) {
                $kinds[] = self::ENV_CONFIG;
            }

            return $kinds;
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = $node->name->toLowerString();
            if (in_array($name, self::REQUEST_FUNCTIONS, true)) {
                return [self::REQUEST_HOST];
            }
            if (in_array($name, self::CONSOLE_FUNCTIONS, true)) {
                return [self::CONSOLE];
            }
            if (in_array($name, self::ENV_FUNCTIONS, true)) {
                return [self::ENV_CONFIG];
            }
            if ($name === 'app') {
                $first = $node->args[0] ?? null;

                return $first instanceof Node\Arg && $first->value instanceof Node\Scalar\String_ && $first->value->value === 'request' ? [self::REQUEST_HOST] : [];
            }
            if (in_array($name, self::KNOWN_FUNCTIONS, true)) {
                return [];
            }

            // A helper of the app: followed one level when its body is one `return`; any other body is `other`.
            $returned = $follow && $helper !== null ? $helper($node->name->toString()) : null;

            return $returned === null ? [self::OTHER] : self::collect($returned, $helper, false);
        }

        return [];
    }
}
