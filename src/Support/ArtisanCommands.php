<?php

namespace Mapit\Support;

use Mapit\Routes\ClassLocator;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The artisan commands the app declares, and the name each one is run by, read the way
 * `Illuminate\Console\Command` reads it: `#[Signature]`, else `$signature`, else `$name`,
 * else `#[AsCommand]`. Attributes count only on the class itself; properties are inherited.
 */
final class ArtisanCommands
{
    public const SYMFONY = 'Symfony\Component\Console\Command\Command';

    private const BASES = [
        'Illuminate\Console\Command',
        'Illuminate\Console\GeneratorCommand',
        'Illuminate\Console\MigrationGeneratorCommand',
        self::SYMFONY,
    ];

    private const SIGNATURE = 'Illuminate\Console\Attributes\Signature';

    private const AS_COMMAND = 'Symfony\Component\Console\Attribute\AsCommand';

    /**
     * Command classes, by file. `name` is null when the code does not write it out. A class in a
     * `Console` namespace with a parent outside the app counts too, when its name can be read.
     * A class with no name of its own that another command extends is a base, not a command.
     *
     * @return list<array{class: string, name: string|null, parent: string, file: string, line: int}>
     */
    public static function classes(ProjectFiles $files): array
    {
        $locator = new ClassLocator($files);
        $found = $extended = [];
        foreach ($files->app() as $file) {
            foreach ((new NodeFinder)->findInstanceOf($files->stmts($file), Stmt\Class_::class) as $class) {
                $fqcn = $class->namespacedName?->toString();
                if ($fqcn === null || $class->extends === null) {
                    continue;
                }
                [$parent, $ancestors] = self::lineage($class, $locator);
                $name = self::name([$class, ...$ancestors]);
                if (! in_array($parent, self::BASES, true)
                    && ($parent === null || $name === null || ! str_contains("\\{$fqcn}", '\\Console\\'))) {
                    continue;
                }
                foreach ($ancestors as $ancestor) {
                    $extended[strtolower((string) $ancestor->namespacedName?->toString())] = true;
                }
                if (! $class->isAbstract()) {
                    $found[] = ['class' => $fqcn, 'name' => $name, 'parent' => (string) $parent, 'file' => $file, 'line' => $class->name->getStartLine()];
                }
            }
        }

        return array_values(array_filter(
            $found,
            static fn (array $command): bool => $command['name'] !== null || ! isset($extended[strtolower($command['class'])]),
        ));
    }

    /**
     * `Artisan::command('orders:prune', function () {})` in the route files.
     *
     * @return list<array{name: string|null, closure: Expr\Closure|Expr\ArrowFunction, file: string, line: int}>
     */
    public static function closures(ProjectFiles $files): array
    {
        $found = [];
        foreach ($files->routes() as $file) {
            foreach ((new NodeFinder)->findInstanceOf($files->stmts($file), Expr\StaticCall::class) as $call) {
                if (! $call->class instanceof Name || ! in_array($call->class->toString(), ['Illuminate\Support\Facades\Artisan', 'Artisan'], true)
                    || ! $call->name instanceof Identifier || strtolower($call->name->toString()) !== 'command') {
                    continue;
                }
                $args = $call->getArgs();
                $closure = $args[1]->value ?? null;
                if (! $closure instanceof Expr\Closure && ! $closure instanceof Expr\ArrowFunction) {
                    continue;
                }
                $found[] = ['name' => self::firstWord($args[0]->value), 'closure' => $closure, 'file' => $file, 'line' => $call->getStartLine()];
            }
        }

        return $found;
    }

    /** @return array{0: string|null, 1: list<Stmt\Class_>} the first parent outside the app, and the ones inside it, nearest first */
    private static function lineage(Stmt\Class_ $class, ClassLocator $locator): array
    {
        $ancestors = [];
        for ($depth = 0; $depth < 10 && $class->extends !== null; $depth++) {
            $parent = $locator->declaration($class->extends->toString());
            if ($parent === null || ! $parent['node'] instanceof Stmt\Class_) {
                return [$class->extends->toString(), $ancestors];
            }
            $class = $parent['node'];
            $ancestors[] = $class;
        }

        return [null, $ancestors];
    }

    /** @param  non-empty-list<Stmt\Class_>  $chain  the class, then its parents in the app */
    private static function name(array $chain): ?string
    {
        $signature = self::attribute($chain[0], self::SIGNATURE, 'signature') ?? self::property($chain, 'signature');
        if ($signature !== null) {
            return self::firstWord($signature);
        }
        $name = self::property($chain, 'name');
        if ($name !== null) {
            return self::firstWord($name);
        }
        $attribute = self::attribute($chain[0], self::AS_COMMAND, 'name');
        if (! $attribute instanceof Scalar\String_) {
            return null;
        }
        // Symfony's `name|alias`; a leading `|` hides the command.
        $names = array_values(array_filter(explode('|', $attribute->value), static fn (string $n): bool => $n !== ''));

        return $names[0] ?? null;
    }

    /**
     * The default of the nearest declaration of a property; `null` and no default say nothing.
     *
     * @param  list<Stmt\Class_>  $chain
     */
    private static function property(array $chain, string $name): ?Expr
    {
        foreach ($chain as $class) {
            foreach ($class->getProperties() as $property) {
                foreach ($property->props as $prop) {
                    if ($prop->name->toString() !== $name) {
                        continue;
                    }
                    $default = $prop->default;

                    return $default instanceof Expr\ConstFetch && strtolower($default->name->toString()) === 'null' ? null : $default;
                }
            }
        }

        return null;
    }

    private static function attribute(Stmt\Class_ $class, string $attribute, string $argument): ?Expr
    {
        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $found) {
                if ($found->name->toString() !== $attribute) {
                    continue;
                }
                foreach ($found->args as $position => $arg) {
                    if ($arg->name === null ? $position === 0 : $arg->name->toString() === $argument) {
                        return $arg->value;
                    }
                }
            }
        }

        return null;
    }

    /** `orders:prune {--days=}` => `orders:prune`; null when the string is not written out. */
    private static function firstWord(Expr $expr): ?string
    {
        if (! $expr instanceof Scalar\String_) {
            return null;
        }
        $word = preg_split('/\s+/', trim($expr->value))[0];

        return $word === '' ? null : $word;
    }
}
