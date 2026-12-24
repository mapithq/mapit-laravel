<?php

namespace Mapit\Doctor\Checks;

use Illuminate\Support\Str;
use Mapit\Doctor\FrameworkTables;
use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Problem;
use Mapit\Doctor\Severity;
use Mapit\Graph\EdgeType;
use Mapit\Graph\NodeType;

/**
 * A migrated table no model maps to. Framework and common package tables, and
 * pivot tables (named by a relation, the `belongsToMany` naming rule, or holding
 * two foreign keys), are expected to have none. A table a query reads or writes is
 * in use without a model (ADR 0038).
 */
final class TablesWithoutModels implements Check
{
    public const CODE = 'table_without_model';

    public function run(GraphIndex $index): iterable
    {
        $pivots = $this->pivots($index);
        foreach ($index->nodes(NodeType::Table) as $table) {
            $name = $table->label;
            $keys = is_array($table->meta['foreign_keys'] ?? null) ? $table->meta['foreign_keys'] : [];
            if ($table->file === null || in_array($name, FrameworkTables::NAMES, true) || isset($pivots[$name]) || count($keys) >= 2) {
                continue;
            }
            if ($index->incoming($table->id, EdgeType::MapsToTable, EdgeType::Reads, EdgeType::Writes) !== []) {
                continue;
            }

            yield new Problem(
                self::CODE, Severity::Low,
                "Table \"{$name}\" is created by a migration, but no model uses it.",
                $table->file, $table->line,
                'If the app reads it through DB::table() or a package, leave it. Otherwise add a model (`php artisan make:model '.Str::studly(Str::singular($name)).'`) or drop the table.',
                $table->id,
            );
        }
    }

    /** @return array<string, true> */
    private function pivots(GraphIndex $index): array
    {
        $pivots = [];
        foreach ($index->nodes(NodeType::Model) as $model) {
            foreach ($index->outgoing($model->id, EdgeType::RelatesTo) as $edge) {
                $named = $edge->meta['pivot_table'] ?? null;
                if (is_string($named)) {
                    $pivots[$named] = true;
                } elseif (in_array($edge->meta['relation'] ?? null, ['belongsToMany', 'morphToMany', 'morphedByMany'], true)) {
                    $pair = [Str::snake(class_basename($edge->from)), Str::snake(class_basename($edge->to))];
                    sort($pair, SORT_STRING);
                    $pivots[implode('_', $pair)] = true;
                }
            }
        }

        return $pivots;
    }
}
