<?php

namespace Mapit\Routes;

use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;

/**
 * `metadata.route_sites` once every extractor has run (ADR 0042, layer 3): a model site learns its table from
 * the model, the routes of a site that reads a table say so (`generated_from`) and the table node lists the
 * sites (`feeds_routes`). No node or edge is added.
 */
final class RouteSiteReport
{
    /**
     * @param  list<array<string, mixed>>  $sites
     * @param  array<string, list<string>>  $routes  the ids of the `dynamic` routes counted at each `file:line`
     * @return list<array<string, mixed>>
     */
    public static function apply(Graph $graph, array $sites, array $routes): array
    {
        $tables = [];
        foreach ($graph->edges() as $edge) {
            if ($edge->type === EdgeType::MapsToTable) {
                $tables[strtolower($edge->from)] = substr($edge->to, strlen('table:'));
            }
        }

        $feeds = [];
        foreach ($sites as $i => $site) {
            if (($site['kind'] ?? null) !== 'database') {
                continue;
            }
            $key = "{$site['file']}:{$site['line']}";
            $table = $site['table'] ?? (isset($site['model']) ? $tables[strtolower("model:{$site['model']}")] ?? null : null);
            if ($table === null) {
                continue;
            }
            $sites[$i]['table'] = $table;
            $feeds[$table][] = $key;
            foreach ($routes[$key] ?? [] as $id) {
                self::annotate($graph, $id, ['generated_from' => ['kind' => 'database', 'table' => $table]]);
            }
        }

        foreach ($feeds as $table => $keys) {
            sort($keys, SORT_STRING);
            self::annotate($graph, "table:{$table}", ['feeds_routes' => $keys]);
        }

        return $sites;
    }

    /**
     * The site a missing route name is reported with: the first with a `kind`, in the order of `route_sites`
     * (most routes first, then file and line).
     *
     * @param  list<array<string, mixed>>  $sites
     * @return array<string, mixed>|null
     */
    public static function generating(array $sites): ?array
    {
        foreach ($sites as $site) {
            if (isset($site['kind'])) {
                return $site;
            }
        }

        return null;
    }

    /**
     * Adds keys to a node that is on the map; one that no extractor gave a node stays off it.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function annotate(Graph $graph, string $id, array $meta): void
    {
        $node = $graph->node($id);
        if ($node !== null) {
            $graph->addNode(new Node($node->id, $node->type, $node->label, $node->file, $node->line, $node->meta + $meta, $node->confidence, $node->evidence));
        }
    }
}
