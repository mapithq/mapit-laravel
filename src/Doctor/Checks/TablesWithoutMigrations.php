<?php

namespace Mapit\Doctor\Checks;

use Mapit\Doctor\FrameworkTables;
use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Problem;
use Mapit\Doctor\Severity;
use Mapit\Graph\Confidence;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Evidence;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Support\ProjectFiles;

/**
 * A table a query names that no migration creates (ADR 0038): only for a `certain` query builder or
 * raw SQL edge, and only when the app has migrations. A table a model maps to is left to
 * `ModelsWithoutMigrations`. Nothing is said when the schema may live elsewhere: a connection prefix,
 * a database catalog, a schema dump, or a migration (of the app or of a package) that names the table.
 */
final class TablesWithoutMigrations implements Check
{
    public const CODE = 'table_without_migration';

    private const VIA = ['query-builder', 'raw-sql'];

    public function run(GraphIndex $index): iterable
    {
        $migrated = array_filter($index->nodes(NodeType::Table), static fn (Node $t): bool => $t->file !== null);
        if ($migrated === [] || $this->dumped($index->files)) {
            return;
        }

        $queried = [];
        foreach ($index->nodes(NodeType::Table) as $table) {
            $name = $table->label;
            if ($table->file !== null || str_contains($name, '.') || preg_match('/^(pg|sqlite)_/i', $name) === 1
                || in_array($name, FrameworkTables::NAMES, true)
                || $index->incoming($table->id, EdgeType::MapsToTable) !== []) {
                continue;
            }
            $query = $this->firstQuery($index, $table->id);
            if ($query !== null) {
                $queried[$name] = [$table, $query];
            }
        }

        $named = $this->namedInMigrations($index->files, array_keys($queried));
        foreach ($queried as $name => [$table, $query]) {
            if (isset($named[$name])) {
                continue;
            }

            yield new Problem(
                self::CODE, Severity::Low,
                "Table \"{$name}\" is queried, but no migration creates it.",
                $query->file, $query->line,
                "If something outside the migrations creates it, leave it. Otherwise correct the name in the query, or add it with `php artisan make:migration create_{$name}_table`.",
                $table->id,
            );
        }
    }

    /** The first `certain` query that bypasses a model, by file and line. */
    private function firstQuery(GraphIndex $index, string $table): ?Evidence
    {
        $queries = array_filter(
            $index->incoming($table, EdgeType::Reads, EdgeType::Writes),
            static fn (Edge $e): bool => $e->confidence === Confidence::Certain && in_array($e->meta['via'] ?? null, self::VIA, true),
        );
        $evidence = array_merge([], ...array_values(array_map(static fn (Edge $e): array => $e->evidence, $queries)));
        usort($evidence, static fn (Evidence $a, Evidence $b): int => strcmp($a->file, $b->file) ?: $a->line <=> $b->line);

        return $evidence[0] ?? null;
    }

    /** `schema:dump` leaves the tables of squashed migrations in `database/schema` only. */
    private function dumped(?ProjectFiles $files): bool
    {
        $dir = $files?->path('database/schema');
        if ($dir === null || ! is_dir($dir)) {
            return false;
        }

        return array_filter(scandir($dir) ?: [], static fn (string $f): bool => ! str_starts_with($f, '.')) !== [];
    }

    /**
     * The tables a migration quotes or creates in SQL: a view, raw DDL, a name held in a constant or
     * a package's own migration. None of these is read as a table, so none may be called missing.
     *
     * @param  list<string>  $tables
     * @return array<string, true>
     */
    private function namedInMigrations(?ProjectFiles $files, array $tables): array
    {
        if ($files === null || $tables === []) {
            return [];
        }

        $named = [];
        foreach ([...array_map($files->path(...), $files->migrations()), ...$this->packageMigrations($files)] as $file) {
            $source = (string) @file_get_contents($file);
            foreach ($tables as $table) {
                $name = preg_quote($table, '/');
                if (preg_match('/[\'"`\[]'.$name.'[\'"`\]]|\b(?:table|view)\s+(?:if\s+not\s+exists\s+)?'.$name.'\b/i', $source) === 1) {
                    $named[$table] = true;
                }
            }
        }

        return $named;
    }

    /** @return list<string> the migrations and stubs installed packages ship, as absolute paths */
    private function packageMigrations(ProjectFiles $files): array
    {
        $entries = static fn (string $dir): array => is_dir($dir)
            ? array_map(static fn (string $f): string => "{$dir}/{$f}", array_values(array_diff(scandir($dir) ?: [], ['.', '..'])))
            : [];

        $found = [];
        foreach ($entries($files->root().'/vendor') as $vendor) {
            foreach ($entries($vendor) as $package) {
                foreach ([...$entries("{$package}/database/migrations"), ...$entries("{$package}/migrations")] as $file) {
                    if (is_file($file) && (str_ends_with($file, '.php') || str_ends_with($file, '.stub'))) {
                        $found[] = $file;
                    }
                }
            }
        }

        return $found;
    }
}
