<?php

namespace Mapit\Routes;

use Mapit\Graph\Node;

/**
 * Routes that are one definition read more than once: the same file, line and name. They differ only in the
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
            if ($route->file === null || $route->line === null) {
                continue;
            }
            $groups[$route->file."\0".$route->line."\0".($route->name ?? '')][$route->id()] = true;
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

    /** @param  list<Node>  $nodes route nodes */
    public static function oneDefinition(array $nodes): bool
    {
        $first = $nodes[0];
        foreach ($nodes as $node) {
            if ($node->file === null || $node->file !== $first->file || $node->line !== $first->line
                || ($node->meta['name'] ?? null) !== ($first->meta['name'] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
