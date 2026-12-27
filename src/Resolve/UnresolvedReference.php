<?php

namespace Mapit\Resolve;

use Mapit\Graph\Evidence;

/** One name the resolver could not link, as listed in `metadata.unresolved`. */
final readonly class UnresolvedReference
{
    public const PLACEHOLDER = 'placeholder';

    public const MISSING_VIEW = 'missing_view';

    public const DANGLING_EDGE = 'dangling_edge';

    public const LIVEWIRE = 'livewire';

    public const QUERY = 'query';

    public const COMMAND = 'command';

    /**
     * @param  list<Evidence>  $evidence
     * @param  array{by: string, value: string, method?: string, reason?: string, site?: array{file: string, line: int, kind: string}, route_file?: string, condition?: string, computed?: bool, unregistered?: array{route_file: string, computed?: bool, condition?: string, site?: array{file: string, line: int, kind: string}}}|null  $target  what was looked for: a route `name`, `uri` or `action`, a `view`, a `livewire` component, the artisan `command` whose name cannot be read, or the reason a query's `table` cannot be read; `reason` when an app wrapper built the name or says why no component was found; `site` with `reason: may_be_generated` (the generating place) or `group_not_registered` (the condition of `route_file`); `unregistered` when such a file is shared but does not decide the reason
     */
    public function __construct(
        public string $kind,
        public string $id,
        public array $evidence,
        public ?string $missing = null,
        public ?array $target = null,
    ) {}

    /** The resolver's own words for a name it could not read: `route($name)`, `route(`x.${id}`)`. */
    public static function isDynamicName(string $name): bool
    {
        return $name === 'route' || $name === '' || strpbrk($name, '${}') !== false;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'kind' => $this->kind,
            'id' => $this->id,
            'missing' => $this->missing,
            'target' => $this->target,
            'evidence' => array_values(array_unique(array_map(
                static fn (Evidence $e): string => "{$e->file}:{$e->line}",
                $this->evidence,
            ))),
        ], static fn ($v): bool => $v !== null);
    }
}
