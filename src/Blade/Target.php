<?php

namespace Mapit\Blade;

/** Where a link or form points, as far as the source says. */
final readonly class Target
{
    public const NAME = 'name';

    public const URI = 'uri';

    public const ACTION = 'action';

    public const DYNAMIC = 'dynamic';

    /** A file in `public/`, not a route (ADR 0041); the value is its path, as for a URI. */
    public const ASSET = 'asset';

    /** @param  list<self>  $choices  for a dynamic target: the targets its ternary branches name */
    public function __construct(
        public string $kind,
        public ?string $value = null,
        public ?string $params = null,
        public array $choices = [],
        /** `helper:<function>` when an app function built the name (ADR 0037). */
        public ?string $via = null,
        /** The name is read through app code, so the edge is a reading, not a statement. */
        public bool $inferred = false,
        /** Why a call of an app wrapper gave no name: `non_literal_argument`, `no_argument`, `prefix_unreadable` or `strip_leaves_space`. */
        public ?string $reason = null,
        /** The wrapper checks `Route::has()`: a missing route gives an empty link, not an exception. Also set on a dead (`strip_leaves_space`) dynamic target. */
        public bool $guarded = false,
        /** For `strip_leaves_space`: the call as written, `shopRoute('panel.orders.show')`. */
        public ?string $call = null,
        /** For `strip_leaves_space`: where the wrapper is declared, `app/helpers.php:12`. */
        public ?string $wrapperAt = null,
        /** A full URL of the app or a relative link, as written; the host is that of a full URL. Both null otherwise. */
        public ?string $raw = null,
        public ?string $host = null,
        /** A full URL that is a link inside the app only because of a route domain, not `APP_URL`. */
        public bool $routed = false,
        /** A link written without a leading `/`: the browser resolves it against the page it is on. */
        public bool $relative = false,
    ) {}
}
