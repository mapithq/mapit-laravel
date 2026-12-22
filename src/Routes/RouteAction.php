<?php

namespace Mapit\Routes;

/**
 * What a route runs: a controller method, a closure, a full-page Livewire
 * component, or something that cannot be
 * resolved statically (then no `handled_by` edge is emitted, never a guess).
 */
final readonly class RouteAction
{
    private function __construct(
        public string $kind,
        public ?string $class = null,
        public ?string $method = null,
        /** Location of the method or closure, relative to the app root. */
        public ?string $file = null,
        public ?int $line = null,
        public bool $inferred = false,
        /** The view name (`view`), the page name (`inertia`) or the destination (`redirect`). */
        public ?string $target = null,
        public ?int $status = null,
        /**
         * `inertia`: the literal prop keys, how each loads, and whether the list is complete.
         *
         * @var array{props: list<string>, flags: array<string, list<string>>, complete: bool}|null
         */
        public ?array $props = null,
    ) {}

    public static function controller(string $class, string $method, ?string $file = null, ?int $line = null, bool $inferred = false): self
    {
        return new self('controller', ltrim($class, '\\'), $method, $file, $line, $inferred);
    }

    public static function closure(string $file, int $line): self
    {
        return new self('closure', file: $file, line: $line);
    }

    /** A full-page Livewire component (Filament pages included): the route renders it. */
    public static function component(string $class, ?string $file = null, ?int $line = null): self
    {
        return new self('component', ltrim($class, '\\'), file: $file, line: $line);
    }

    /** `Route::view()`: renders a view, no controller. */
    public static function view(string $name): self
    {
        return new self('view', target: $name);
    }

    /**
     * `Route::inertia()`: renders an Inertia page, no controller.
     *
     * @param  array{props: list<string>, flags: array<string, list<string>>, complete: bool}  $props
     */
    public static function inertia(string $component, array $props): self
    {
        return new self('inertia', target: $component, props: $props);
    }

    /** `Route::redirect()` / `Route::permanentRedirect()`: sends the visitor to `$destination`. */
    public static function redirect(string $destination, int $status = 302): self
    {
        return new self('redirect', target: $destination, status: $status);
    }

    public static function unresolved(): self
    {
        return new self('unresolved');
    }

    public function isResolved(): bool
    {
        return $this->kind !== 'unresolved';
    }

    public function isComponent(): bool
    {
        return $this->kind === 'component';
    }

    public function isView(): bool
    {
        return $this->kind === 'view';
    }

    public function isInertia(): bool
    {
        return $this->kind === 'inertia';
    }

    public function isRedirect(): bool
    {
        return $this->kind === 'redirect';
    }

    public function isClosure(): bool
    {
        return $this->kind === 'closure';
    }

    /** `controller_action:<FQCN>@<method>` or `controller_action:closure@<file>:<line>`; null when unresolved. */
    public function nodeId(): ?string
    {
        return match ($this->kind) {
            'controller' => "controller_action:{$this->class}@{$this->method}",
            'closure' => "controller_action:closure@{$this->file}:{$this->line}",
            default => null,
        };
    }

    /** Both resolved and the same: one controller method, one closure (file and line), or one view, page or destination. */
    public function sameAs(self $other): bool
    {
        if (! $this->isResolved() || ! $other->isResolved() || $this->kind !== $other->kind) {
            return false;
        }

        return match ($this->kind) {
            'closure' => $this->file === $other->file && $this->line === $other->line,
            'controller', 'component' => strcasecmp((string) $this->class, (string) $other->class) === 0
                && strcasecmp((string) $this->method, (string) $other->method) === 0,
            default => $this->target === $other->target,
        };
    }
}
