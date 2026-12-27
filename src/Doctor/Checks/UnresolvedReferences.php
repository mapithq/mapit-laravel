<?php

namespace Mapit\Doctor\Checks;

use Mapit\Doctor\GeneratedNames;
use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Problem;
use Mapit\Doctor\Severity;
use Mapit\Doctor\UnregisteredNames;
use Mapit\Graph\EdgeType;
use Mapit\Graph\NodeType;
use Mapit\Resolve\UnresolvedReference;

/**
 * `metadata.unresolved` in plain words. A route name used by a link or form is
 * left out: BrokenLinks reports it as high.
 */
final class UnresolvedReferences implements Check
{
    public const CODE = 'unresolved';

    /** Why the table of a query could not be read (ADR 0038), worded as the viewer words it. */
    private const QUERY_REASONS = [
        'variable' => 'takes its table or connection name from a variable',
        'property' => 'takes its table or connection name from a property',
        'config' => 'takes its table or connection name from config() or env()',
        'expression' => 'builds its table or connection name in code',
        'raw-sql' => 'is raw SQL that Mapit cannot read',
    ];

    public function run(GraphIndex $index): iterable
    {
        foreach ($index->unresolved as $entry) {
            $target = is_array($entry['target'] ?? null) ? $entry['target'] : null;
            $kind = (string) ($entry['kind'] ?? '');
            $id = (string) ($entry['id'] ?? '');
            if ($this->reportedAsBrokenLink($index, $id, $target)) {
                continue;
            }
            [$severity, $message, $fix] = $this->describe($kind, $id, $target, $entry['missing'] ?? null);
            if (($target['by'] ?? null) === 'name' && ! BrokenLinks::isDynamic((string) ($target['value'] ?? ''))) {
                [$severity, $message, $fix] = $this->missingName($index, $target, [$severity, $message, $fix]);
            }
            $sites = is_array($entry['evidence'] ?? null) ? $entry['evidence'] : [];
            [$file, $line] = $this->site($sites[0] ?? null);
            $more = count($sites) > 1 ? ' Used in '.count($sites).' places.' : '';

            yield new Problem(self::CODE, $severity, $message.$more, $file, $line, $fix, in_array($kind, [UnresolvedReference::DANGLING_EDGE, UnresolvedReference::LIVEWIRE, UnresolvedReference::COMMAND], true) ? null : $id);
        }
    }

    /**
     * A route name with no route, when the routes are cached, the app generates routes or a route file was not
     * registered; else as given.
     *
     * @param  array<string, mixed>  $target
     * @param  array{Severity, string, string}  $report
     * @return array{Severity, string, string}
     */
    private function missingName(GraphIndex $index, array $target, array $report): array
    {
        $value = (string) ($target['value'] ?? '');
        $method = isset($target['method']) ? " ({$target['method']})" : '';
        [$severity, , $fix] = $report;

        // A name some route has (with another method) is not missing from the routes.
        if ($index->routesCached && ! in_array($value, $index->routeNames(), true)) {
            return [$severity, "route('{$value}'){$method} has no route in the cached routes: it throws when this line runs. ".GeneratedNames::CACHED, GeneratedNames::CACHED_FIX.' If the name is still missing: '.$fix];
        }
        if (($target['reason'] ?? null) === 'group_not_registered') {
            $hint = UnregisteredNames::describe($target);

            return [Severity::Low, "route('{$value}'){$method} has no route in this run. {$hint['message']}", $hint['fix']];
        }
        // An unregistered file is said after the generating site, or after a name a registered route is as close to.
        $unregistered = is_array($target['unregistered'] ?? null) ? ' '.UnregisteredNames::describe($target['unregistered'])['message'] : '';

        if (($target['reason'] ?? null) !== 'may_be_generated') {
            return [$report[0], $report[1].$unregistered, $report[2]];
        }

        $booted = $index->scanMode !== 'static';
        $hint = GeneratedNames::describe($index->routeSites, $booted, $value);
        $lead = $booted
            ? "route('{$value}'){$method} has no route in this scan: it throws when this line runs. "
            : "route('{$value}'){$method} is none of the route names read from the code. ";

        // The severity it has without a site: at most medium here, which a scan of the code alone does not lower.
        return [$severity, $lead.$hint['message'].$unregistered, $hint['fix']];
    }

    /** @param  array<string, mixed>|null  $target */
    private function reportedAsBrokenLink(GraphIndex $index, string $id, ?array $target): bool
    {
        if (($target['by'] ?? null) !== 'name' || BrokenLinks::isDynamic((string) ($target['value'] ?? ''))) {
            return false;
        }
        foreach ($index->incoming($id, EdgeType::NavigatesTo, EdgeType::SubmitsTo) as $edge) {
            if ($index->graph->node($edge->from)?->type === NodeType::UiElement) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $target
     * @return array{Severity, string, string}
     */
    private function describe(string $kind, string $id, ?array $target, mixed $missing): array
    {
        $value = (string) ($target['value'] ?? '');
        $method = isset($target['method']) ? " ({$target['method']})" : '';

        return match (true) {
            $kind === UnresolvedReference::QUERY => [
                Severity::Low,
                'A query here '.(self::QUERY_REASONS[$value] ?? "names a table Mapit cannot read ({$value})").'; Mapit cannot tell which table it touches.',
                'Nothing to do if this is intended; '.($value === 'raw-sql'
                    ? 'Mapit reads hand-written SQL only as one simple statement in a string literal.'
                    : 'a literal table name or a class constant lets Mapit draw it.'),
            ],
            $kind === UnresolvedReference::COMMAND => [
                Severity::Low,
                "The name of the artisan command {$value} is not written out in the code, so what it does is not on the map.",
                'Nothing to do if this is intended; a literal $signature, $name or #[AsCommand] name lets Mapit draw it.',
            ],
            $kind === UnresolvedReference::DANGLING_EDGE => [Severity::Low, 'A link to '.(is_string($missing) ? $missing : $id).' was dropped: its target does not exist.', 'Usually a class that was renamed or removed; check the code at this line.'],
            $kind === UnresolvedReference::LIVEWIRE && ($target['reason'] ?? null) === 'dynamic' => [Severity::Low, "A Livewire component named at run time ({$value}) cannot be checked statically.", 'Nothing to do if the name is always valid.'],
            $kind === UnresolvedReference::LIVEWIRE && ($target['reason'] ?? null) === 'no-method' => [Severity::Low, "No Livewire component that renders this view declares a public method \"{$value}\".", 'If a package trait or base class provides it, ignore this; otherwise add the method or fix the name.'],
            $kind === UnresolvedReference::LIVEWIRE => [Severity::Low, "No class was found for the Livewire component \"{$value}\".", 'If a package registers it, ignore this; otherwise check the name and the class namespace.'],
            ($target['by'] ?? null) === 'view' => [Severity::Medium, "View \"{$value}\" was not found: rendering it throws InvalidArgumentException.", 'Create resources/views/'.str_replace('.', '/', $value).'.blade.php (or .php), or fix the view name.'],
            ($target['by'] ?? null) === 'action' => [Severity::Medium, "No route uses {$value}.", 'Add a route for this action, or fix the action name.'],
            ($target['by'] ?? null) === 'uri' => [Severity::Low, 'No route for '.(($target['method'] ?? 'GET').' '.(is_string($target['path'] ?? null) ? $target['path'] : $value)).self::whereAsked($target).'.', 'If it is a static file or another app, ignore this; otherwise add the route or use route() with its name.'],
            BrokenLinks::isDynamic($value) => [Severity::Low, "A route name built at run time{$method} cannot be checked statically.", 'Nothing to do if the name is always valid; a literal route() name lets Mapit check it.'],
            ($target['by'] ?? null) === 'name' => [Severity::Medium, "route('{$value}'){$method} has no route with this name: it throws when this line runs.", "Define a route named '{$value}', or fix the name."],
            default => [Severity::Low, "{$kind}: {$id} could not be resolved.", 'Check the code at this line.'],
        };
    }

    /**
     * Where the link was asked from, when the graph says so: the domain of the page and, for a relative
     * link, the route it was resolved against.
     *
     * @param  array<string, mixed>  $target
     */
    private static function whereAsked(array $target): string
    {
        $domain = is_string($target['domain'] ?? null) ? $target['domain'] : null;
        $base = is_string($target['base'] ?? null) ? $target['base'] : null;
        // A base is said only when every link agrees on it: with several bases there is none to name.
        if (($target['relative'] ?? false) === true && $base !== null) {
            return " (relative to {$base}".($domain !== null ? " on {$domain}" : '').')';
        }
        if (($target['relative'] ?? false) === true && ($target['reason'] ?? null) === 'base-tag') {
            return ' (relative link on a page with <base href>, which Mapit does not follow)'.($domain !== null ? " on {$domain}" : '');
        }
        if (($target['several_bases'] ?? false) === true) {
            return ' (relative link; the links have several bases)'.($domain !== null ? " on {$domain}" : '');
        }

        return $domain !== null ? " on {$domain}" : '';
    }

    /** @return array{string|null, int|null} from `file:line` */
    private function site(mixed $site): array
    {
        if (! is_string($site) || ! preg_match('/^(.*):(\d+)$/', $site, $m)) {
            return [null, null];
        }

        return [$m[1], (int) $m[2]];
    }
}
