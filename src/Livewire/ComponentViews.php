<?php

namespace Mapit\Livewire;

use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** Which of the app's components render each view, so that a `wire:click` in a view names a method (ADR 0039). */
final class ComponentViews
{
    /** @var array<string, list<string>>|null view name => component classes, sorted */
    private ?array $map = null;

    public function __construct(
        private readonly ProjectFiles $files,
        private readonly ClassLocator $locator,
        private readonly ComponentRegistry $registry,
    ) {}

    /** @return array<string, list<string>> */
    public function all(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $this->map = [];
        $views = $this->files->viewNames();
        foreach ($this->files->app() as $file) {
            foreach ((new NodeFinder)->findInstanceOf($this->files->stmts($file), Stmt\Class_::class) as $node) {
                $class = $node->namespacedName?->toString();
                // The class must be where autoloading looks for it, and able to be rendered.
                if ($class === null || $node->isAbstract() || ($this->locator->declaration($class)['file'] ?? null) !== $file
                    || ! $this->registry->isComponent($class)) {
                    continue;
                }
                foreach ($this->registry->views($class, $this->registry->nameOf($class), $views) as $view) {
                    $this->map[$view['view']][$class] = $class;
                }
            }
        }
        foreach ($this->map as $view => $classes) {
            sort($classes, SORT_STRING);
            $this->map[$view] = $classes;
        }

        return $this->map;
    }

    /**
     * What `wire:…="action"` in a view runs. `certain` only when one component renders the view.
     *
     * @return array{classes: list<string>, inferred: bool} no class when none declares a public method of that name
     */
    public function targets(string $view, string $action): array
    {
        $renderers = $this->all()[$view] ?? [];

        return [
            'classes' => array_values(array_filter($renderers, fn (string $class): bool => $this->registry->declaresPublic($class, $action))),
            'inferred' => count($renderers) > 1,
        ];
    }

    /** `$set`, `$toggle`, `$refresh`, `$dispatch`, `$parent.save`: handled by Livewire, not by a method of this class. */
    public static function isMagic(string $action): bool
    {
        return str_starts_with($action, '$');
    }
}
