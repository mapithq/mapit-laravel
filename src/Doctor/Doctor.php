<?php

namespace Mapit\Doctor;

use Mapit\Doctor\Checks\BrokenLinks;
use Mapit\Doctor\Checks\Check;
use Mapit\Doctor\Checks\ConditionalRouteFiles;
use Mapit\Doctor\Checks\MissingAuth;
use Mapit\Doctor\Checks\MissingCsrf;
use Mapit\Doctor\Checks\ModelsWithoutMigrations;
use Mapit\Doctor\Checks\OrphanedRoutes;
use Mapit\Doctor\Checks\RouteConditionsConflict;
use Mapit\Doctor\Checks\TablesWithoutMigrations;
use Mapit\Doctor\Checks\TablesWithoutModels;
use Mapit\Doctor\Checks\UnresolvedReferences;
use Mapit\Doctor\Checks\UnroutedActions;
use Mapit\Graph\Graph;
use Mapit\Support\ProjectFiles;

/**
 * Reads the resolved graph for likely mistakes (ADR 0032). Runs after the
 * resolver, never changes the graph, and is deterministic.
 */
final class Doctor
{
    /** @var list<Check> */
    private array $checks;

    /** @param  list<Check>|null  $checks */
    public function __construct(?array $checks = null)
    {
        $this->checks = $checks ?? [
            new BrokenLinks,
            new MissingCsrf,
            new MissingAuth,
            new OrphanedRoutes,
            new ConditionalRouteFiles,
            new RouteConditionsConflict,
            new UnroutedActions,
            new ModelsWithoutMigrations,
            new TablesWithoutModels,
            new TablesWithoutMigrations,
            new UnresolvedReferences,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $unresolved  `metadata.unresolved`
     * @param  list<array<string, mixed>>  $routeSites  `metadata.route_sites`
     * @param  bool  $routesCached  the routes came from Laravel's route cache
     * @return list<Problem> most severe first
     */
    public function diagnose(Graph $graph, array $unresolved = [], ?ProjectFiles $files = null, ?string $scanMode = null, array $routeSites = [], bool $routesCached = false): array
    {
        $index = new GraphIndex($graph, $unresolved, $files, $scanMode, $routeSites, $routesCached);
        $problems = [];
        foreach ($this->checks as $check) {
            foreach ($check->run($index) as $problem) {
                $problems[] = $problem;
            }
        }
        usort($problems, Problem::compare(...));

        return $problems;
    }

    /**
     * @param  list<array<string, mixed>>  $problems  `metadata.problems`
     * @return array{high: int, medium: int, low: int}
     */
    public static function counts(array $problems): array
    {
        $counts = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($problems as $problem) {
            $counts[$problem['severity']]++;
        }

        return $counts;
    }
}
