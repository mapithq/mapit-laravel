<?php

namespace Mapit\Doctor\Checks;

use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Problem;
use Mapit\Doctor\Routes;
use Mapit\Doctor\Severity;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;

/**
 * A route read under a condition and under its negation (`shop_enabled()` and `! (shop_enabled())`), which the
 * route extractor records as `meta.condition_conflict` (ADR 0034, amendment). Taken as written, such a route is
 * registered only if the call answers differently the second time. Mapit reads the code and runs none of it, so
 * the problem is `low` (it never fails `mapit:doctor`) and says it as a possibility. The route stays on the map.
 *
 * One problem per cause, not per route: a route file guarded by one pair of conditions is one line, with the
 * number of routes it holds. A route that is one definition read more than once (a prefix or a domain differs)
 * counts once. A runtime scan reports only a route the router did not register: one it did register can register.
 */
final class RouteConditionsConflict implements Check
{
    public const CODE = 'route_conditions_conflict';

    public function run(GraphIndex $index): iterable
    {
        $groups = [];
        foreach ($index->nodes(NodeType::Route) as $route) {
            $conflict = $route->meta['condition_conflict'] ?? null;
            if (! is_array($conflict) || ! Routes::ownedByApp($route) || ! $this->reportable($route, $index)) {
                continue;
            }
            // Both conditions on one line (`goto` back to it, or one line of source): a contradiction Mapit cannot tell from the one `if` read twice.
            if ($conflict['site'] === $conflict['negation_site'] || $this->setsConfig($conflict, $index)) {
                continue;
            }

            $key = implode("\0", [$route->file, $conflict['condition'], $conflict['site']['file'], $conflict['site']['line'], $conflict['negation_site']['file'], $conflict['negation_site']['line']]);
            // One definition read under several prefixes or domains is one route here.
            $definition = $route->meta['variant_of'] ?? $route->id;
            $groups[$key]['conflict'] = $conflict;
            $groups[$key]['definitions'][$definition] = true;
            // The first route of the file; of one definition read several times, the one read first.
            if (! isset($groups[$key]['first']) || $this->order($route) < $this->order($groups[$key]['first'])) {
                $groups[$key]['first'] = $route;
            }
        }

        foreach ($groups as $group) {
            /** @var Node $first */
            $first = $group['first'];
            $conflict = $group['conflict'];
            $others = count($group['definitions']) - 1;
            $variants = (int) ($first->meta['variants'] ?? 0);

            $where = Routes::describe($first).' ('.$first->file.($first->line !== null ? ":{$first->line}" : '').')';
            $subject = $others > 0 ? "{$where} and {$others} more ".($others === 1 ? 'route' : 'routes')." in {$first->file} are" : "{$where} is";
            $asked = $this->asked($conflict);
            $negation = "{$conflict['negation_site']['file']}:{$conflict['negation_site']['line']}";

            yield new Problem(
                self::CODE, Severity::Low,
                "{$subject} read under {$conflict['condition']} ({$conflict['site']['file']}:{$conflict['site']['line']}) and under {$conflict['negation']} ({$negation}) at once"
                .($variants > 1 && $others === 0 ? " (one of {$variants} readings of this route)" : '')
                .". If {$asked} gives the same answer both times, ".($others > 0 ? 'these routes' : 'this route').' can never be registered. Mapit read this from the code without running it and may be wrong.',
                $first->file, $first->line,
                "Check {$negation}. If the routes should load, change one of the two conditions; if not, that branch is dead code and can go. If {$asked} can answer differently the second time (it reads state that changes in between), leave the code as it is. Mapit keeps these routes on the map either way.",
                $first->id,
            );
        }
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function order(Node $route): array
    {
        return [$route->line ?? 0, ($route->meta['variant_of'] ?? $route->id) === $route->id ? 0 : 1, $route->id];
    }

    /** A runtime scan took the route from the router when it registered it: that is proof it can register. */
    private function reportable(Node $route, GraphIndex $index): bool
    {
        return $index->scanMode !== 'runtime' || ($route->meta['not_registered_at_runtime'] ?? false) === true;
    }

    /** `config('key')` whose key one of the two files sets (`config(['key' => ...])`, `Config::set('key', ...)`): it can differ between the two reads. */
    private function setsConfig(array $conflict, GraphIndex $index): bool
    {
        if ($index->files === null || preg_match_all('/config\(\s*[\'"]([^\'"]+)[\'"]/', $conflict['condition'].' '.$conflict['negation'], $m) < 1) {
            return false;
        }
        foreach (array_unique([$conflict['site']['file'], $conflict['negation_site']['file']]) as $file) {
            $source = $index->files->read($file);
            foreach (array_unique($m[1]) as $key) {
                $quoted = preg_quote($key, '/');
                if (preg_match("/(?:Config::set|config\\(\\)->set)\\(\\s*['\"]{$quoted}['\"]/", $source) === 1
                    || preg_match("/\\bconfig\\(\\s*\\[[^\\]]*['\"]{$quoted}['\"]\\s*=>/s", $source) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** What the two conditions ask, as the one that is not written negated. */
    private function asked(array $conflict): string
    {
        foreach ([$conflict['condition'], $conflict['negation']] as $text) {
            if (! str_starts_with($text, '!')) {
                return $text;
            }
        }

        return ltrim(substr($conflict['condition'], 1));
    }
}
