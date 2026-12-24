<?php

namespace Mapit\Routes;

use PhpParser\Node\Stmt\Class_;

/**
 * Whether a resolved class name is a class of the framework the route readers know. One rule for all of them: by the
 * full name, or by the global alias unless the app declares a class of that name. A short name alone says nothing (an
 * app may have a model `Route` or `File`).
 */
final class FrameworkNames
{
    private const FACADES = 'Illuminate\Support\Facades\\';

    private const ROUTING = ['Illuminate\Routing\Router', 'Illuminate\Routing\RouteRegistrar'];

    /** @var array<string, bool> */
    private array $routing = [];

    public function __construct(private readonly ClassLocator $locator) {}

    public function is(string $class, string $full, ?string $alias = null): bool
    {
        return $class === $full || ($class === $alias && $this->locator->declaration($class) === null);
    }

    public function isFacade(string $class, string $facade): bool
    {
        return $this->is($class, self::FACADES.$facade, $facade);
    }

    /** The `Route` facade or its alias, the classes behind it, or a class of the app that extends one of them. */
    public function isRouting(string $class): bool
    {
        return $this->routing[$class] ??= $this->routes($class, 0);
    }

    private function routes(string $class, int $depth): bool
    {
        if (in_array($class, self::ROUTING, true) || $this->isFacade($class, 'Route')) {
            return true;
        }
        $declaration = $depth > 5 ? null : ($this->locator->declaration($class)['node'] ?? null);

        return $declaration instanceof Class_ && $declaration->extends !== null
            && $this->routes($declaration->extends->toString(), $depth + 1);
    }
}
