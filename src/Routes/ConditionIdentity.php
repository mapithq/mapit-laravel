<?php

namespace Mapit\Routes;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * What a condition asks, for the one kind that gives the same answer each time it is read: a `key` that two
 * conditions share when they ask the same thing, and `neg` for whether the condition says the opposite of the
 * key (`! config('a')`, `config('a') !== 'x'`). Used to tell that a route is read under a condition and under its
 * negation. The comparison is by name resolved from the AST, never by the printed text, and is narrow on purpose:
 * everything else gives `null` and is never compared (a variable, a property, an array read, a call on a call, a
 * call with an argument that is not a literal, a call that changes between two reads, `&&`, `||`, closures).
 */
final class ConditionIdentity
{
    /** Calls that answer differently each time they are read. */
    private const CHANGING = '/^(now|today|tomorrow|yesterday|time|microtime|hrtime|uniqid|random\w*|rand|mt_rand|lcg_value|shuffle|fake|pull|pop|shift|next|increment|decrement|once|sample)$/i';

    /** Classes whose calls answer differently each time they are read. */
    private const CHANGING_CLASSES = '/^(Carbon|CarbonImmutable|CarbonPeriod|Date|DateTime|DateTimeImmutable|Str|Lottery|Uuid|Ulid|Arr|Number|Sleep|Context)$/i';

    /** Helpers that are the framework's even in a namespaced file. */
    private const GLOBAL_HELPERS = ['config', 'env', 'app'];

    /**
     * @param  string  $file  the file the condition is in: `$this->on()` is one call in one file only
     * @return array{key: string, neg: bool}|null
     */
    public static function of(Expr $cond, string $file = ''): ?array
    {
        $neg = false;
        while ($cond instanceof Expr\BooleanNot) {
            $neg = ! $neg;
            $cond = $cond->expr;
        }

        $compared = match (true) {
            $cond instanceof Expr\BinaryOp\Identical => ['===', false],
            $cond instanceof Expr\BinaryOp\NotIdentical => ['===', true],
            $cond instanceof Expr\BinaryOp\Equal => ['==', false],
            $cond instanceof Expr\BinaryOp\NotEqual => ['==', true],
            default => null,
        };
        if ($compared !== null) {
            /** @var Expr\BinaryOp $cond */
            $literal = self::literal($cond->right);
            $call = $cond->left;
            if ($literal === null) {
                $literal = self::literal($cond->left);
                $call = $cond->right;
            }
            $key = $literal === null ? null : self::call($call, $file);

            return $key === null ? null : ['key' => "{$key} {$compared[0]} {$literal}", 'neg' => $neg !== $compared[1]];
        }

        $key = self::call($cond, $file);

        return $key === null ? null : ['key' => $key, 'neg' => $neg];
    }

    private static function call(Node $expr, string $file): ?string
    {
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Name) {
            // `config` is the framework's helper in any namespace (and `\config` in a file with none).
            $bare = strtolower(ltrim($expr->name->toString(), '\\'));
            $global = in_array($bare, self::GLOBAL_HELPERS, true);
            $name = $global ? $bare : self::resolved($expr->name);
            $short = strtolower(ltrim((string) strrchr('\\'.$name, '\\'), '\\'));
            if (preg_match(self::CHANGING, $short) === 1) {
                return null;
            }
            if ($global && in_array($name, ['config', 'env'], true)) {
                $args = self::literals($expr->args);

                return $args === null || $args === '' ? null : "{$name}({$args})";
            }

            return $expr->args === [] && ! $global ? "{$name}()" : null;
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && $expr->name instanceof Node\Identifier && $expr->args === []) {
            $class = $expr->class->toString();
            // `self`, `static`, `parent` and a name PHP could not resolve are not FullyQualified.
            if (! $expr->class->isFullyQualified()
                || preg_match(self::CHANGING_CLASSES, ltrim((string) strrchr('\\'.$class, '\\'), '\\')) === 1
                || preg_match(self::CHANGING, $expr->name->toString()) === 1) {
                return null;
            }

            return "{$class}::{$expr->name->toString()}()";
        }

        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            if ($expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->args === [] && preg_match(self::CHANGING, $expr->name->toString()) !== 1) {
                // One class, so one file: `$this->on()` in two files is not the same call.
                return '$this->'.$expr->name->toString()."() @{$file}";
            }
            if ($expr->var instanceof Expr\FuncCall && $expr->var->name instanceof Name && ! $expr->var->name->isFullyQualified()
                && strtolower($expr->var->name->toString()) === 'app' && $expr->var->args === [] && $expr->name->toString() === 'environment') {
                $args = self::literals($expr->args);

                return $args === null ? null : "app()->environment({$args})";
            }
        }

        return null;
    }

    /** The name as PHP resolves it; an unqualified function that is not imported may also be the global one, so it is keyed by its namespace. */
    private static function resolved(Name $name): string
    {
        $namespaced = $name->getAttribute('namespacedName');

        return ltrim($namespaced instanceof Name ? $namespaced->toString() : $name->toString(), '\\');
    }

    /** @param  array<Node\Arg|Node\VariadicPlaceholder>  $args @return string|null the literals by value, or null if one is not a literal */
    private static function literals(array $args): ?string
    {
        $values = [];
        foreach ($args as $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack || $arg->name !== null || ($literal = self::literal($arg->value)) === null) {
                return null;
            }
            $values[] = $literal;
        }

        return implode(',', $values);
    }

    private static function literal(Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof Scalar\String_ => json_encode($expr->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $expr instanceof Scalar\Int_ => (string) $expr->value,
            $expr instanceof Scalar\Float_ => (string) $expr->value,
            $expr instanceof Expr\ConstFetch && in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true) => strtolower($expr->name->toString()),
            default => null,
        };
    }
}
