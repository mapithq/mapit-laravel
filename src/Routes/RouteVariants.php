<?php

namespace Mapit\Routes;

use Mapit\Graph\Node;

/**
 * Routes that are one definition read more than once: the same file, line, registering call and name. They differ only in the
 * domain or prefix a condition or a variable gave their group (ADR 0034, amendment). One rule, shared by
 * the route extractor (which marks them) and the resolver (which splits a name over them).
 */
final class RouteVariants
{
    /**
     * For every route that has a sibling: how many variants its definition has and the id of the one read first.
     *
     * @param  list<RouteDefinition>  $routes  in read order
     * @return array<string, array{variants: int, variant_of: string}> route id => marks
     */
    public static function mark(array $routes): array
    {
        $groups = [];
        foreach ($routes as $route) {
            // A registration site is shared by every route of a loop, so it says nothing about the definition.
            if ($route->file === null || $route->line === null || $route->atRegistration) {
                continue;
            }
            // The call that registers the route tells two routes written on one line apart; a group prefix or a
            // domain does not change it.
            $groups[implode("\0", [$route->file, $route->line, $route->definedAt ?? '', $route->name ?? ''])][$route->id()] = true;
        }

        $marks = [];
        foreach ($groups as $ids) {
            $ids = array_keys($ids);
            if (count($ids) < 2) {
                continue;
            }
            foreach ($ids as $id) {
                $marks[$id] = ['variants' => count($ids), 'variant_of' => $ids[0]];
            }
        }

        return $marks;
    }

    /**
     * Whether route nodes are one definition: `mark()` gave them the same `variant_of`.
     *
     * @param  list<Node>  $nodes  route nodes
     */
    public static function oneDefinition(array $nodes): bool
    {
        $of = $nodes[0]->meta['variant_of'] ?? null;

        foreach ($nodes as $node) {
            if ($of === null || ($node->meta['variant_of'] ?? null) !== $of) {
                return false;
            }
        }

        return true;
    }
}
