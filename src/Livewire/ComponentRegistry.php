<?php

namespace Mapit\Livewire;

use Illuminate\Support\Str;
use Mapit\Blade\ClassComponents;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Livewire's naming rules, read from source (ADR 0039): a component name to its class, and a class to the views it
 * renders. Follows Livewire 3.6; nothing is autoloaded.
 */
final class ComponentRegistry
{
    public const VIA_CLASS = 'class';

    public const VIA_REGISTERED = 'registered';

    public const VIA_NAMESPACE = 'namespace';

    public const VIA_LEGACY = 'legacy-namespace';

    private const DEFAULT = 'App\\Livewire';

    private const DEFAULT_V2 = 'App\\Http\\Livewire';

    private readonly ClassComponents $renders;

    /** @var array<string, string>|null name => class */
    private ?array $registered = null;

    /** @var array{?string, bool}|null the literal `class_namespace`, and whether the config sets one that is not literal */
    private ?array $config = null;

    /** @param  ?int  $major  the installed Livewire major; unknown is read as 3 or later */
    public function __construct(
        private readonly ProjectFiles $files,
        private readonly ClassLocator $locator,
        private readonly ?int $major,
    ) {
        $this->renders = new ClassComponents($locator);
    }

    /** @return array{class: string, via: string, inferred: bool}|null null when no class has the name */
    public function resolve(string $name): ?array
    {
        $class = $this->registered()[$name] ?? null;
        if ($class !== null) {
            return $this->locator->declaration($class) === null ? null
                : ['class' => $class, 'via' => self::VIA_REGISTERED, 'inferred' => false];
        }
        if (preg_match('/^[\w-]+(\.[\w-]+)*$/', $name) !== 1) {
            return null; // a package's `pkg::name`
        }

        [$configured, $computed] = $this->config();
        $default = $this->isV2() ? self::DEFAULT_V2 : self::DEFAULT;
        $class = $this->classUnder($configured ?? $default, $name);
        if ($class !== null) {
            return ['class' => $class, 'via' => self::VIA_NAMESPACE, 'inferred' => $computed];
        }
        if ($configured !== null) {
            return null;
        }
        $class = $this->classUnder($this->isV2() ? self::DEFAULT : self::DEFAULT_V2, $name);

        return $class === null ? null : ['class' => $class, 'via' => self::VIA_LEGACY, 'inferred' => true];
    }

    /** The name Livewire gives a class that is used without one. */
    public function nameOf(string $class): string
    {
        $alias = array_search($class, $this->registered(), true);
        if ($alias !== false) {
            return (string) $alias;
        }
        $namespace = ($this->config()[0] ?? ($this->isV2() ? self::DEFAULT_V2 : self::DEFAULT)).'\\';
        $relative = str_starts_with($class, $namespace) ? substr($class, strlen($namespace)) : $class;
        $name = implode('.', array_map(Str::kebab(...), explode('\\', $relative)));

        return Str::replaceEnd('.index', '', $name);
    }

    /**
     * The views a component renders: each literal one `render()` returns, or, with no `render()` at all, the view
     * Livewire 3 picks by name.
     *
     * @param  array<string, string>  $views  view name => file
     * @return list<array{view: string, file: ?string, line: ?int}> `file` and `line` of the `view()` call
     */
    public function views(string $class, string $name, array $views): array
    {
        $found = [];
        foreach ($this->renders->renders($class) as $render) {
            if ($render['view'] !== null) {
                $found[$render['view']] ??= ['view' => $render['view'], 'file' => $render['file'], 'line' => $render['line']];
            }
        }
        if ($found === [] && ! $this->isV2() && $this->rendersByName($class) && isset($views["livewire.{$name}"])) {
            return [['view' => "livewire.{$name}", 'file' => null, 'line' => null]];
        }

        return array_values($found);
    }

    /** A Filament page or widget is read by the Filament extractor. */
    public function isFilament(string $class, int $depth = 0): bool
    {
        if (str_starts_with($class, 'Filament\\')) {
            return true;
        }
        $node = $depth > 5 ? null : ($this->locator->declaration($class)['node'] ?? null);
        $parent = $node instanceof Stmt\Class_ ? $node->extends?->toString() : null;

        return $parent !== null && $this->isFilament($parent, $depth + 1);
    }

    /**
     * A class that extends Livewire's component, through the app's own classes or, under a component namespace,
     * through a package's.
     */
    public function isComponent(string $class, int $depth = 0): bool
    {
        $node = $depth > 5 ? null : ($this->locator->declaration($class)['node'] ?? null);
        $parent = $node instanceof Stmt\Class_ ? $node->extends?->toString() : null;
        if ($parent === null || str_starts_with($parent, 'Filament\\')) {
            return false;
        }
        if (in_array($parent, ['Livewire\\Component', 'Livewire\\Volt\\Component'], true)) {
            return true;
        }
        if ($this->locator->declaration($parent) !== null) {
            return $this->isComponent($parent, $depth + 1);
        }

        return $this->isUnderNamespace($class);
    }

    /** Whether the class, a parent or a trait in the app declares `$method` public. */
    public function declaresPublic(string $class, string $method, int $depth = 0): bool
    {
        $node = $depth > 5 ? null : ($this->locator->declaration($class)['node'] ?? null);
        if ($node === null) {
            return false;
        }
        $declared = $node->getMethod($method);
        if ($declared !== null) {
            return $declared->isPublic();
        }
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                if ($this->declaresPublic($trait->toString(), $method, $depth + 1)) {
                    return true;
                }
            }
        }

        return $node instanceof Stmt\Class_ && $node->extends !== null && $this->declaresPublic($node->extends->toString(), $method, $depth + 1);
    }

    private function isUnderNamespace(string $class): bool
    {
        $namespaces = $this->config()[0] === null ? [self::DEFAULT, self::DEFAULT_V2] : [$this->config()[0]];
        foreach ($namespaces as $namespace) {
            if (str_starts_with($class, $namespace.'\\')) {
                return true;
            }
        }

        return false;
    }

    /** Whether nothing between the class and `Livewire\Component` can declare `render()`. */
    private function rendersByName(string $class, int $depth = 0): bool
    {
        if ($class === 'Livewire\\Component') {
            return true;
        }
        $node = $depth > 5 ? null : ($this->locator->declaration($class)['node'] ?? null);
        if (! $node instanceof Stmt\Class_ && ! $node instanceof Stmt\Trait_) {
            return false; // a package's base class may render anything
        }
        if ($node->getMethod('render') !== null) {
            return false;
        }
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                // A package's trait (pagination, uploads) is not expected to render.
                if ($this->locator->declaration($trait->toString()) !== null && ! $this->rendersByName($trait->toString(), $depth + 1)) {
                    return false;
                }
            }
        }
        if ($node instanceof Stmt\Trait_) {
            return true;
        }

        return $node->extends !== null && $this->rendersByName($node->extends->toString(), $depth + 1);
    }

    private function isV2(): bool
    {
        return $this->major !== null && $this->major < 3;
    }

    private function classUnder(string $namespace, string $name): ?string
    {
        $class = $namespace.'\\'.implode('\\', array_map(Str::studly(...), explode('.', $name)));
        foreach ($this->isV2() ? [$class] : [$class, $class.'\\Index'] as $candidate) {
            if ($this->locator->declaration($candidate) !== null) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return array{?string, bool} */
    private function config(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }
        if (! is_file($this->files->path('config/livewire.php'))) {
            return $this->config = [null, false];
        }
        foreach ((new NodeFinder)->findInstanceOf($this->files->stmts('config/livewire.php'), ArrayItem::class) as $item) {
            if ($item->key instanceof String_ && $item->key->value === 'class_namespace') {
                return $this->config = $item->value instanceof String_
                    ? [trim($item->value->value, '\\'), false]
                    : [null, true];
            }
        }

        return $this->config = [null, false];
    }

    /** @return array<string, string> literal `Livewire::component('name', Class::class)` calls in `app/` */
    private function registered(): array
    {
        if ($this->registered !== null) {
            return $this->registered;
        }

        $this->registered = [];
        foreach ($this->files->app() as $file) {
            if (! str_contains($this->files->read($file), 'Livewire::component')) {
                continue;
            }
            foreach ((new NodeFinder)->findInstanceOf($this->files->stmts($file), Expr\StaticCall::class) as $call) {
                if (! $call->class instanceof Name || ! in_array($call->class->toString(), ['Livewire', 'Livewire\\Livewire'], true)
                    || $call->isFirstClassCallable() || strcasecmp((string) $call->name, 'component') !== 0) {
                    continue;
                }
                [$name, $class] = array_map(static fn (?Arg $arg): ?Expr => $arg?->value, [$call->getArgs()[0] ?? null, $call->getArgs()[1] ?? null]);
                $class = match (true) {
                    $class instanceof String_ => ltrim($class->value, '\\'),
                    $class instanceof Expr\ClassConstFetch && $class->class instanceof Name => $class->class->toString(),
                    default => null,
                };
                if ($name instanceof String_ && $class !== null) {
                    $this->registered[$name->value] = $class;
                }
            }
        }

        return $this->registered;
    }
}
