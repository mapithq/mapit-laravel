<?php

namespace Mapit\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Mapit\Doctor\Doctor;
use Mapit\Graph\Confidence;
use Mapit\Graph\Graph;
use Mapit\Output\AtomicFile;
use Mapit\Output\HtmlWriter;
use Mapit\Output\JsonWriter;
use Mapit\Routes\HostRoutes;
use Mapit\Routes\HostRunner;
use Mapit\Routes\HostRunResult;
use Mapit\Routes\RouteOrigins;
use Mapit\Routes\RouteSource;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Routes\StaticFallback;
use Mapit\Scanner;
use Mapit\Support\BrowserOpener;
use Mapit\Support\ProjectFiles;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ScanCommand extends Command
{
    /** @var string */
    protected $signature = 'mapit:scan
        {--json : Print the stats as JSON instead of tables}
        {--output= : Where to write the graph (default: storage/mapit/graph.json); index.html goes next to it}
        {--open : Open the viewer in the browser after scanning}
        {--host=* : Also read the routes the app loads for this host (repeat for up to 5)}
        {--scheme= : Scheme used with --host: http (default) or https}
        {--no-static-fallback : Do not add the routes of route files the router did not register (read from the code, inferred)}
        {--internal-host-run : Used by --host; not for direct use}';

    /** @var string */
    protected $description = 'Statically analyze this Laravel app and build its living map';

    public function handle(Scanner $scanner, JsonWriter $writer, HtmlWriter $html, BrowserOpener $opener, HostRoutes $hostRoutes, HostRunner $runner, StaticFallback $staticFallback): int
    {
        if ($this->option('internal-host-run')) {
            return $this->hostRun();
        }

        $hosts = array_values(array_unique(array_map(strtolower(...), (array) $this->option('host'))));
        $scheme = $this->option('scheme');
        if (($error = $this->hostOptionsError($hosts, $scheme, $scanner)) !== null) {
            $this->components->error($error);

            return self::FAILURE;
        }
        $scheme = is_string($scheme) ? strtolower($scheme) : 'http';

        $path = $this->outputPath();
        $viewer = dirname($path).'/index.html';
        if (basename($path) === 'index.html') {
            $this->components->error('--output cannot be named index.html: the viewer is written there.');

            return self::FAILURE;
        }
        if (is_dir($path)) {
            $this->components->error("--output must be a file path, but {$path} is a directory.");

            return self::FAILURE;
        }

        $started = hrtime(true);
        $hostRoutes->clear();
        $staticFallback->enabled = ! $this->option('no-static-fallback');
        $runs = $this->runHosts($hosts, $scheme, $runner, $hostRoutes);
        $name = config('app.name');
        try {
            $result = $scanner->scan($this->laravel->basePath(), is_string($name) ? $name : null);
            $hostReport = $this->hostReport($runs, $hostRoutes);
        } finally {
            // A later command in this process must not merge them.
            $hostRoutes->clear();
            $staticFallback->enabled = true;
        }

        $metadata = $result->metadata;
        $read = array_keys(array_filter($runs, static fn (HostRunResult $run): bool => $run->error === null));
        if ($read !== [] && ($metadata['scan_mode'] ?? null) === 'runtime') {
            $metadata['scan_host'] = ['hosts' => $read, 'scheme' => $scheme];
        }
        $status = $this->hostStatus($runs, $hostReport);

        $json = $writer->encode($result->graph, $metadata);
        try {
            AtomicFile::write($path, $json);
            $html->write($json, $viewer, $this->laravel->basePath());
            $this->ignoreOutput(dirname($path));
        } catch (\RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $milliseconds = intdiv(hrtime(true) - $started, 1_000_000);

        $stats = [...$result->metadata['stats'], ...$result->graph->stats()];
        $certain = $stats['edges'] - $stats['inferred_edges'];
        $unresolved = count($result->metadata['unresolved']);

        if ($this->option('json')) {
            $this->line(json_encode([
                ...$stats,
                'certain_edges' => $certain,
                'unresolved' => $unresolved,
                'problems' => Doctor::counts($result->metadata['problems']),
                'output' => $this->display($path),
                'viewer' => $this->display($viewer),
                ...array_intersect_key($result->metadata, ['scan_mode' => true, 'fallback_reason' => true, 'route_fallback' => true]),
                ...($hostReport === [] ? [] : ['host_runs' => $hostReport]),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            if ($this->option('open')) {
                $opener->open($viewer);
            }

            return $status;
        }

        $this->newLine();
        $this->table(['Node type', 'Nodes'], [
            ...$this->rows($stats['nodes_by_type']),
            ['Total', $stats['nodes']],
        ]);
        $this->table(['Edge type', 'Edges', 'Certain', 'Inferred'], [
            ...$this->edgeRows($result->graph),
            ['Total', $stats['edges'], $certain, $stats['inferred_edges']],
        ]);

        if (($result->metadata['scan_mode'] ?? null) === 'static') {
            $this->components->warn('Routes were read in static mode, not from the router: package routes are missing and others may be too.');
            $this->line("  Reason: {$result->metadata['fallback_reason']}");
        }
        if (isset($result->metadata['route_fallback'])) {
            $fallback = $result->metadata['route_fallback'];
            $hint = $this->hostHint($result->graph);
            $this->components->warn("{$fallback['routes']} route(s) in {$fallback['files']} route file(s) were not registered in this run and are read from the code (inferred): a file loaded under any condition is added, not only a host check, and so is one the app never loads at run time (a test or a disabled feature). {$hint}Pass --no-static-fallback to leave them out.");
        }
        foreach ($hostReport as $report) {
            $report['ok'] ? $this->components->info($report['message']) : $this->components->error($report['message']);
            foreach ($report['warnings'] as $warning) {
                $this->components->warn($warning);
            }
        }
        if ($unresolved > 0) {
            $this->components->warn("{$unresolved} reference(s) could not be resolved (see metadata.unresolved).");
        }
        $problems = Doctor::counts($result->metadata['problems']);
        if (array_sum($problems) > 0) {
            $this->components->warn("Problems: {$problems['high']} high, {$problems['medium']} medium, {$problems['low']} low. Run `php artisan mapit:doctor` or open the viewer's Problems tab.");
        }
        $this->components->info("Scanned {$stats['files_scanned']} files in {$milliseconds} ms → {$this->display($path)}");

        $this->line("  Viewer: {$this->display($viewer)}");

        if ($this->option('open') && ! $opener->open($viewer)) {
            $this->components->warn('Could not open a browser; open the viewer file yourself.');
        }

        return $status;
    }

    /**
     * The exit code of the first child that failed (ADR 0042). A host whose routes are not
     * in the graph for another reason must not look like success either.
     *
     * @param  array<string, HostRunResult>  $runs
     * @param  list<array{ok: bool}>  $report
     */
    private function hostStatus(array $runs, array $report): int
    {
        foreach ($runs as $run) {
            if ($run->error !== null) {
                return $run->exitCode ?: self::FAILURE;
            }
        }

        return in_array(false, array_column($report, 'ok'), true) ? self::FAILURE : self::SUCCESS;
    }

    /** What a child prints goes through as it comes; with `--json`, only to stderr. */
    private function streamChild(string $type, string $chunk): void
    {
        $output = $this->output->getOutput();
        if ($this->option('json')) {
            if (! $output instanceof ConsoleOutputInterface) {
                return;
            }
            $output = $output->getErrorOutput();
        }
        $output->write($chunk, false, OutputInterface::OUTPUT_RAW);
    }

    /** @param  list<string>  $hosts */
    private function hostOptionsError(array $hosts, mixed $scheme, Scanner $scanner): ?string
    {
        if ($hosts === []) {
            return $scheme === null ? null : '--scheme is only used with --host.';
        }
        foreach ($hosts as $host) {
            if (! HostRunner::isValidHost($host)) {
                return "--host takes a host name such as panel.shop.test (optionally with a port), without a scheme or path: '{$host}' is not one.";
            }
        }
        if (count($hosts) > HostRunner::MAX_HOSTS) {
            return '--host can be given at most '.HostRunner::MAX_HOSTS.' times.';
        }
        if ($scheme !== null && ! in_array(strtolower((string) $scheme), ['http', 'https'], true)) {
            return '--scheme must be http or https.';
        }

        return $scanner->readsRouter() ? null : '--host needs runtime mode: this scan reads route files only.';
    }

    /**
     * @param  list<string>  $hosts
     * @return array<string, HostRunResult>
     */
    private function runHosts(array $hosts, string $scheme, HostRunner $runner, HostRoutes $hostRoutes): array
    {
        $environment = $this->hasOption('env') ? $this->option('env') : null;
        $runs = [];
        foreach ($hosts as $host) {
            if (! $this->option('json')) {
                $this->line("  Reading routes with host {$host}...");
            }
            $runs[$host] = $runner->run($host, $scheme, is_string($environment) ? $environment : null, $this->streamChild(...));
            if ($runs[$host]->error === null) {
                $hostRoutes->add($host, $runs[$host]->routes);
            }
        }

        return $runs;
    }

    /**
     * One entry per host, for the console and `--json`.
     *
     * @param  array<string, HostRunResult>  $runs
     * @return list<array{host: string, ok: bool, new_routes: ?int, message: string, warnings: list<string>}>
     */
    private function hostReport(array $runs, HostRoutes $hostRoutes): array
    {
        $report = [];
        foreach ($runs as $host => $run) {
            $added = $hostRoutes->added($host);
            $warnings = [];
            if ($run->error !== null) {
                $message = "The app did not boot with host {$host}: {$run->error} The result of the plain run is kept.";
            } elseif ($added === null) {
                $message = "Routes of host {$host} were not added: the router of this run could not be read.";
            } else {
                $message = $added === 0 ? "No new routes with host {$host}." : "{$added} new route(s) with host {$host}.";
                $warnings = $this->hostWarnings($host, (string) $run->seenHost);
            }
            $report[] = [
                'host' => $host,
                'ok' => $run->error === null && $added !== null,
                'new_routes' => $added,
                'message' => $message,
                'warnings' => $warnings,
            ];
        }

        return $report;
    }

    /** @return list<string> */
    private function hostWarnings(string $host, string $seen): array
    {
        $warnings = [];
        if ($this->laravel instanceof Application && $this->laravel->routesAreCached()) {
            $warnings[] = 'Routes are cached, so --host cannot change which routes load. Run php artisan route:clear and scan again.';
        }
        $name = explode(':', $host)[0];
        if ($this->laravel instanceof Application && $this->laravel->configurationIsCached()) {
            $warnings[] = 'Config is cached, so --host may not change request(). Run php artisan config:clear and scan again.';
        } elseif (strtolower($seen) !== $name) {
            $warnings[] = "request()->getHost() was '{$seen}', not '{$name}', in that run: config/app.php does not take app.url from APP_URL. Conditions on request() did not see the host.";
        }

        return $warnings;
    }

    /** The child of a `--host` run (ADR 0042): reads the routes and hands them to the parent. */
    private function hostRun(): int
    {
        $result = getenv(HostRunner::RESULT);
        if ($result === false || $result === '') {
            $this->components->error('--internal-host-run is used by --host and cannot be run directly.');

            return self::FAILURE;
        }

        $root = $this->laravel->basePath();
        $reader = new RuntimeRouteReader($this->laravel->make('router'), $root, fallback: StaticFallback::off(), origins: $this->laravel->make(RouteOrigins::class));
        $fallback = null;
        $routes = RouteSource::definitions(ProjectFiles::for($root), $reader, $fallback);
        if ($fallback !== null) {
            HostRunner::writeError($result, new \RuntimeException($fallback), $root);

            return self::FAILURE;
        }
        HostRunner::write($result, $routes, $this->laravel->make('request')->getHost());

        return self::SUCCESS;
    }

    /** `--host` helps only for a file guarded by a request-host check, so it is suggested only then. */
    private function hostHint(Graph $graph): string
    {
        foreach ($graph->nodes() as $node) {
            if (($node->meta['not_registered_at_runtime'] ?? false) === true && ($node->meta['condition_kind'] ?? null) === 'request_host') {
                return 'Some are guarded by a request-host check: scan with --host=<host> to load them. ';
            }
        }

        return '';
    }

    private function outputPath(): string
    {
        $path = $this->option('output');
        if (! is_string($path) || $path === '') {
            return $this->laravel->storagePath('mapit/graph.json');
        }

        // Relative paths are relative to the app, not to wherever artisan was run from.
        return preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path) ? $path : $this->laravel->basePath($path);
    }

    /**
     * Laravel does not ignore storage/mapit by itself. Only the default folder:
     * a `*` rule in a folder chosen with --output could hide the user's files.
     */
    private function ignoreOutput(string $directory): void
    {
        $ignore = $directory.'/.gitignore';
        if ($directory === dirname($this->laravel->storagePath('mapit/graph.json')) && ! file_exists($ignore)) {
            AtomicFile::write($ignore, "*\n");
        }
    }

    private function display(string $path): string
    {
        $base = $this->laravel->basePath().DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array{string, int}>
     */
    private function rows(array $counts): array
    {
        return array_map(static fn (string $type, int $count): array => [$type, $count], array_keys($counts), array_values($counts));
    }

    /** @return list<array{string, int, int, int}> */
    private function edgeRows(Graph $graph): array
    {
        $rows = [];
        foreach ($graph->edges() as $edge) {
            $type = $edge->type->value;
            $rows[$type] ??= [$type, 0, 0, 0];
            $rows[$type][1]++;
            $rows[$type][$edge->confidence === Confidence::Certain ? 2 : 3]++;
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }
}
