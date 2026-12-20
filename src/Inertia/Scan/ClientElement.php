<?php

namespace Mapit\Inertia\Scan;

/** A link, form or button on an Inertia page, as a client reader found it. */
final readonly class ClientElement
{
    /**
     * @param  string  $kind  `link`, `button` or `form`
     * @param  string  $targetKind  `literal`, `pattern`, `route`, `action` or `dynamic`
     * @param  bool  $methodGuessed  the method in the id is not the one the code states (a Wayfinder action: the route has it)
     * @param  list<int>  $lines  other lines that prove it: where the handler makes the call
     * @param  list<string>  $only
     * @param  list<array{expr: string, line: int}>  $conditions  the `v-if` / `{#if}` it sits under, outermost first
     * @param  bool  $rewritten  Inertia rewrites the target before visiting it: `<Link>`, `<Form>`, `use:inertia={{ href }}`
     * @param  string|null  $anchor  set for an element of an `<a>`: `href` when its link is followed, `call` when its handler visits
     * @param  bool  $unfollowed  the `<a>` has a click handler that visits nothing and may or may not cancel the click
     */
    public function __construct(
        public string $kind,
        public string $method,
        public string $targetKind,
        public string $target,
        public string $label,
        public int $line,
        public array $lines = [],
        public array $only = [],
        public array $conditions = [],
        public bool $methodGuessed = false,
        public bool $rewritten = false,
        public ?string $anchor = null,
        public bool $unfollowed = false,
    ) {}
}
