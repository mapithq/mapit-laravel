<?php

namespace Mapit\Doctor\Checks;

use Mapit\Doctor\GeneratedNames;
use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Problem;
use Mapit\Doctor\Severity;
use Mapit\Doctor\UnregisteredNames;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Resolve\UnresolvedReference;

/**
 * A link, form or button whose `route('name')` names no route: Laravel throws
 * `RouteNotFoundException` when the page renders. Names built at run time are
 * left to the unresolved check, since they cannot be read.
 */
final class BrokenLinks implements Check
{
    public const CODE = 'broken_link';

    public function run(GraphIndex $index): iterable
    {
        foreach ($index->nodes(NodeType::UiElement) as $element) {
            foreach ($index->outgoing($element->id, EdgeType::NavigatesTo, EdgeType::SubmitsTo) as $edge) {
                // A wrapper that checks `Route::has()` gives an empty link for a missing route: the page renders.
                // An unguarded one calls `route()`, which throws, so its missing route is a broken link.
                if (($edge->meta['guarded'] ?? false) === true) {
                    continue;
                }
                $target = $index->graph->node($edge->to);
                $name = $target?->meta['name'] ?? null;
                if ($target === null || ($target->meta['unresolved'] ?? false) !== true || ! is_string($name) || self::isDynamic($name)) {
                    continue;
                }
                $verb = $edge->type === EdgeType::NavigatesTo ? 'points to' : 'submits to';
                $at = $edge->evidence[0];
                [$code, $severity, $message, $fix] = $this->describe($index, $edge->to, "\"{$element->label}\" {$verb} route('{$name}')", $name);

                yield new Problem($code, $severity, $message, $element->file ?? $at->file, $element->line ?? $at->line, $fix, $element->id);
            }

            yield from $this->deadWrapperName($element);
        }
    }

    /** @return array{string, Severity, string, string} code, severity, message and fix */
    private function describe(GraphIndex $index, string $placeholder, string $link, string $name): array
    {
        $names = $index->routeNames();
        $did = $this->fix($name, $names);

        // A name some route has (with another method) is not missing from the routes.
        if ($index->routesCached && ! in_array($name, $names, true)) {
            return [self::CODE, Severity::High, "{$link}, which the cached routes do not have: the page fails to render. ".GeneratedNames::CACHED, GeneratedNames::CACHED_FIX.' If the name is still missing: '.$did];
        }

        $target = $index->targetFor($placeholder) ?? [];
        $close = str_starts_with($did, 'Did you mean') ? ' '.strstr($did, '?', true).'?' : '';
        if (($target['reason'] ?? null) === 'group_not_registered') {
            $hint = UnregisteredNames::describe($target);

            // Laravel throws here, but the route may well exist where the app runs: low, and still a broken link.
            return [self::CODE, Severity::Low, "{$link}, which has no route in this run. {$hint['message']}", $hint['fix'].$close];
        }

        // An unregistered file is said after the generating site, or after a name a registered route is as close to.
        $unregistered = is_array($target['unregistered'] ?? null) ? ' '.UnregisteredNames::describe($target['unregistered'])['message'] : '';

        if (($target['reason'] ?? null) !== 'may_be_generated') {
            return [self::CODE, Severity::High, "{$link}, which does not exist: the page fails to render.{$unregistered}", $did];
        }

        $booted = $index->scanMode !== 'static';
        $hint = GeneratedNames::describe($index->routeSites, $booted, $name);

        // A booted app holds the generated routes, so the link is as broken as without a site: same code and severity.
        return [
            $booted ? self::CODE : UnresolvedReferences::CODE,
            $booted ? Severity::High : Severity::Medium,
            $link.($booted ? ', which has no route in this scan: the page fails to render. ' : ', which none of the routes read from the code has. ').$hint['message'].$unregistered,
            $hint['fix'].$close,
        ];
    }

    /**
     * A wrapper call whose strip step leaves a space in the name (ADR 0037): no route has such a name, so an unguarded
     * wrapper throws and a guarded one prints an empty link. The reader draws no edge for it, so it is read off the element.
     *
     * @return iterable<Problem>
     */
    private function deadWrapperName(Node $element): iterable
    {
        $name = $element->meta['target_name'] ?? null;
        if (($element->meta['target_reason'] ?? null) !== 'strip_leaves_space' || ! is_string($name)) {
            return;
        }
        $call = is_string($element->meta['target_call'] ?? null) ? $element->meta['target_call'] : 'the wrapper';
        $wrapper = strstr($call, '(', true) ?: $call;
        $guarded = ($element->meta['target_guarded'] ?? false) === true;
        $at = $element->meta['target_wrapper_at'] ?? null;

        // `panel. orders.show`: what follows the space is the name the page meant.
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $meant = end($parts) ?: $name;
        $where = is_string($at) ? " ({$at})" : '';
        $verb = preg_match('/:(form|button):[A-Za-z]*:\?(~\d+)?$/', $element->id) === 1 ? 'submits to' : 'points to';

        yield new Problem(
            self::CODE, $guarded ? Severity::Medium : Severity::High,
            "\"{$element->label}\" {$verb} {$call}, which builds the route name \"{$name}\": no route can have a space, so "
                .($guarded ? 'the link is empty.' : 'the page fails to render.'),
            $element->file, $element->line,
            "Call {$wrapper}('{$meant}') without the prefix, or fix the str_replace in {$wrapper}{$where}.",
            $element->id,
        );
    }

    public static function isDynamic(string $name): bool
    {
        return UnresolvedReference::isDynamicName($name);
    }

    /** @param  list<string>  $names */
    private function fix(string $name, array $names): string
    {
        $close = array_filter($names, static fn (string $n): bool => levenshtein($n, $name) <= max(2, intdiv(strlen($name), 5)));
        usort($close, static fn (string $a, string $b): int => levenshtein($a, $name) <=> levenshtein($b, $name) ?: strcmp($a, $b));
        $close = array_slice($close, 0, 3);

        return $close === []
            ? "Define a route named '{$name}' (->name('{$name}')), or point the element at an existing route."
            : "Did you mean '".implode("', '", $close)."'? Otherwise define a route named '{$name}'.";
    }
}
