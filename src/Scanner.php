<?php

namespace Mapit;

use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use Mapit\Detect\StackDetector;
use Mapit\Doctor\Doctor;
use Mapit\Doctor\Problem;
use Mapit\Extractors\BladeExtractor;
use Mapit\Extractors\CommandExtractor;
use Mapit\Extractors\ControllerExtractor;
use Mapit\Extractors\EventExtractor;
use Mapit\Extractors\Extractor;
use Mapit\Extractors\FilamentExtractor;
use Mapit\Extractors\FormRequestExtractor;
use Mapit\Extractors\InertiaExtractor;
use Mapit\Extractors\JobExtractor;
use Mapit\Extractors\LivewireExtractor;
use Mapit\Extractors\MigrationExtractor;
use Mapit\Extractors\ModelExtractor;
use Mapit\Extractors\NotificationExtractor;
use Mapit\Extractors\PolicyExtractor;
use Mapit\Extractors\RouteExtractor;
use Mapit\Extractors\ScheduleExtractor;
use Mapit\Graph\Graph;
use Mapit\Resolve\ExternalUsage;
use Mapit\Resolve\LabelTranslator;
use Mapit\Resolve\Resolver;
use Mapit\Resolve\UnresolvedReference;
use Mapit\Routes\RouteSiteReport;
use Mapit\Support\MemoryLimit;
use Mapit\Support\ProjectFiles;
use Mapit\Support\Translations;

/** The whole pipeline: detect the stack, run the extractors in order, resolve names. Writes nothing. */
final class Scanner
{
    /** @param  list<Extractor>  $extractors  run in this order */
    public function __construct(
        private readonly array $extractors,
        private readonly StackDetector $detector = new StackDetector,
        private readonly Resolver $resolver = new Resolver,
    ) {}

    /** Routes come from the application's router when it can be read (ADR 0006). */
    public static function forApplication(Application $app): self
    {
        return new self([
            RouteExtractor::forApplication($app),
            ControllerExtractor::forApplication($app),
            new InertiaExtractor,
            new FormRequestExtractor,
            new ModelExtractor,
            new MigrationExtractor,
            new BladeExtractor,
            new PolicyExtractor,
            new FilamentExtractor,
            new LivewireExtractor,
            new EventExtractor,
            new JobExtractor,
            new NotificationExtractor,
            new CommandExtractor,
            new ScheduleExtractor,
        ]);
    }

    /** Reads files only, for a project that is not the running application. */
    public static function staticOnly(): self
    {
        return new self([
            new RouteExtractor,
            new ControllerExtractor,
            new InertiaExtractor,
            new FormRequestExtractor,
            new ModelExtractor,
            new MigrationExtractor,
            new BladeExtractor,
            new PolicyExtractor,
            new FilamentExtractor,
            new LivewireExtractor,
            new EventExtractor,
            new JobExtractor,
            new NotificationExtractor,
            new CommandExtractor,
            new ScheduleExtractor,
        ]);
    }

    /** Whether routes come from a booted router (`--host` needs one). */
    public function readsRouter(): bool
    {
        foreach ($this->extractors as $extractor) {
            if ($extractor instanceof RouteExtractor && $extractor->readsRouter()) {
                return true;
            }
        }

        return false;
    }

    public function scan(string $root, ?string $appName = null): ScanResult
    {
        MemoryLimit::atLeast('512M');

        $started = hrtime(true);
        $stack = $this->detector->detect($root);
        $files = ProjectFiles::for($root);

        $graph = new Graph;
        $ran = [];
        $mode = [];
        $routes = null;
        $unreadable = [];
        foreach ($this->extractors as $extractor) {
            if ($extractor->supports($stack)) {
                $extractor->extract($files, $graph);
                $ran[] = class_basename($extractor);
            }
            if ($extractor instanceof CommandExtractor) {
                $unreadable = $extractor->unreadable();
            }
            if ($extractor instanceof RouteExtractor) {
                $reason = $extractor->fallbackReason();
                $mode = $reason === null ? ['scan_mode' => 'runtime'] : ['scan_mode' => 'static', 'fallback_reason' => $reason];
                // A static scan boots nothing, so no route has a registration site.
                $origins = $reason === null ? $extractor->originsReport() : ['mode' => 'static', 'untraced' => 0];
                if ($origins !== null) {
                    $mode['route_origins'] = $origins;
                }
                $routes = $extractor;
                if ($reason === null && $extractor->fallbackReport()['files'] > 0) {
                    $mode['route_fallback'] = $extractor->fallbackReport();
                }
            }
        }
        // After every extractor: a model site's table is what the model maps to.
        $sites = $routes === null ? [] : RouteSiteReport::apply($graph, $routes->sitesReport(), $routes->siteRoutes());
        if ($sites !== []) {
            $mode['route_sites'] = $sites;
        }
        // A scan that fell back to the code read every file, so it has none that was not registered.
        $unregistered = $routes === null || ($mode['scan_mode'] ?? null) !== 'runtime' ? [] : $routes->unregisteredFiles();
        $resolved = $this->resolver->resolve($graph, $files, RouteSiteReport::generating($sites), $unregistered, $unreadable);
        $labelled = (new LabelTranslator)->apply($resolved->graph, Translations::for($files));
        (new ExternalUsage)->apply($labelled, $files);
        sort($ran, SORT_STRING);
        $unresolved = array_map(static fn (UnresolvedReference $u): array => $u->toArray(), $resolved->unresolved);
        $cached = ($mode['route_origins']['mode'] ?? null) === 'cached';
        $problems = (new Doctor)->diagnose($labelled, $unresolved, $files, $mode['scan_mode'] ?? null, $sites, $cached);

        return new ScanResult($labelled, [
            'app_name' => $appName !== null && $appName !== '' ? $appName : basename($files->root()),
            'laravel_version' => $stack->laravelVersion ?? 'unknown',
            'php_version' => PHP_VERSION,
            'mapit_version' => $this->version(),
            'scanned_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'extractors' => $ran,
            ...$mode,
            'stats' => [
                'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
                'files_from_cache' => 0,
                'files_scanned' => count($files->all()),
            ],
            'unresolved' => $unresolved,
            'problems' => array_map(static fn (Problem $p): array => $p->toArray(), $problems),
        ]);
    }

    private function version(): string
    {
        // The package was renamed from mapithq/laravel: look up the new name first, then the old one.
        foreach (['mapithq/mapit-laravel', 'mapithq/laravel'] as $package) {
            if (InstalledVersions::isInstalled($package)) {
                return InstalledVersions::getPrettyVersion($package) ?? 'dev';
            }
        }

        return 'dev';
    }
}
