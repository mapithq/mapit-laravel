<?php

namespace Mapit\Detect;

/**
 * What the scanned app is built with, as far as its manifests say. Extractors use
 * it to decide whether they apply (`Extractor::supports()`).
 */
final readonly class Stack
{
    public function __construct(
        /** Exact version from composer.lock when present, else the composer.json constraint. */
        public ?string $laravelVersion = null,
        /** Major version; for a constraint with several alternatives, the lowest one. */
        public ?int $laravelMajor = null,
        public bool $hasLivewire = false,
        public bool $hasFilament = false,
        public bool $hasInertia = false,
        public bool $hasVue = false,
        public bool $hasReact = false,
        public FrontendTool $frontendTool = FrontendTool::None,
        /** Like `laravelMajor`, for `filament/filament`. */
        public ?int $filamentMajor = null,
        /** `inertiajs/inertia-laravel` is a Composer dependency. `hasInertia` also fires on the npm side alone. */
        public bool $hasInertiaServer = false,
        /** Like `laravelMajor`, for `inertiajs/inertia-laravel`. */
        public ?int $inertiaMajor = null,
        public bool $hasSvelte = false,
        /**
         * Inertia clients in `package.json`, any of `vue3`, `vue2`, `react`, `svelte`, in that order.
         *
         * @var list<string>
         */
        public array $inertiaClients = [],
        /** Like `laravelMajor`, for `livewire/livewire`. */
        public ?int $livewireMajor = null,
    ) {}
}
