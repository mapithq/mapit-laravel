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
    ) {}
}
