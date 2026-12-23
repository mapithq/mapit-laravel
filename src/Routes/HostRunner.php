<?php

namespace Mapit\Routes;

use Dotenv\Dotenv;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Process;
use Mapit\Support\SourceLines;
use Throwable;

/**
 * Boots the app once more, as for one host, and reads its routes (ADR 0042). Route files
 * are loaded while the application boots, before a command runs, so a host can only be
 * given to a new process: `resources/host-prepend.php` sets `$_SERVER['HTTP_HOST']` and
 * friends before the app boots, and `APP_URL` in its environment is what the console
 * kernel builds `request()` from.
 *
 * The child writes its result to a temporary file named in `MAPIT_HOST_RUN`, so output
 * the app prints while booting cannot corrupt it.
 */
final class HostRunner
{
    /** The variable that makes a process a host run; its value is the result file. */
    public const RESULT = 'MAPIT_HOST_RUN';

    public const MAX_HOSTS = 5;

    private const TIMEOUT_SECONDS = 300;

    public function __construct(private readonly Application $app) {}

    /** `host` or `host:port`, without a scheme or a path. */
    public static function isValidHost(string $host): bool
    {
        return preg_match('/^[a-z0-9_]([a-z0-9_.\-]*[a-z0-9_])?(:\d{1,5})?$/iD', $host) === 1;
    }

    /** @param  (callable(string, string): void)|null  $output  receives what the child prints, as it prints it */
    public function run(string $host, string $scheme, ?string $environment = null, ?callable $output = null): HostRunResult
    {
        $result = tempnam(sys_get_temp_dir(), 'mapit-host-');
        if ($result === false) {
            return new HostRunResult(error: 'No temporary file could be created for the host run.');
        }

        try {
            // Quoted for the ini parser; forward slashes work on every system.
            $prepend = str_replace('\\', '/', dirname(__DIR__, 2).'/resources/host-prepend.php');
            $command = [PHP_BINARY, '-d', "auto_prepend_file=\"{$prepend}\"", 'artisan', 'mapit:scan', '--internal-host-run', '--no-ansi', '--no-interaction'];
            if ($environment !== null) {
                $command[] = "--env={$environment}";
            }

            $process = Process::path($this->app->basePath())
                ->env([...$this->environment($host, $scheme), self::RESULT => $result])
                ->timeout(self::TIMEOUT_SECONDS)
                ->run($command, $output);

            return $this->read($result, $process->exitCode(), $process->errorOutput()."\n".$process->output());
        } catch (Throwable $e) {
            return new HostRunResult(error: RouteSource::reason($e, $this->app->basePath()));
        } finally {
            @unlink($result);
        }
    }

    /** What the child writes: the routes it read and the host `request()` reported. */
    public static function write(string $file, array $routes, string $seenHost): void
    {
        file_put_contents($file, serialize(['routes' => $routes, 'host' => $seenHost]));
    }

    /** What the child writes when the app throws; the last one wins. */
    public static function writeError(string $file, Throwable $e, string $root): void
    {
        file_put_contents($file, serialize(['error' => RouteSource::reason($e, $root)]));
    }

    private function read(string $file, ?int $exitCode, string $output): HostRunResult
    {
        $content = (string) file_get_contents($file);
        $data = $content === '' ? false : @unserialize($content, ['allowed_classes' => [RouteDefinition::class, RouteAction::class, MiddlewareUse::class]]);
        $data = is_array($data) ? $data : [];

        if ($exitCode === 0 && isset($data['routes'])) {
            return new HostRunResult($data['routes'], $data['host']);
        }

        return new HostRunResult(error: $data['error'] ?? $this->firstLines($output), exitCode: $exitCode ?: 1);
    }

    /** For a crash that never reached the exception handler: the class and message as artisan printed them. */
    private function firstLines(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', SourceLines::split($output))));
        $text = RouteSource::withoutPaths(implode(' ', array_slice($lines, 0, 2)), $this->app->basePath());

        return $text === '' ? 'The process gave no output.' : mb_substr($text, 0, 200);
    }

    /**
     * @return array<string, string|false> `false` removes a variable from the child
     */
    private function environment(string $host, string $scheme): array
    {
        return [
            ...$this->fromEnvironmentFile(),
            'APP_URL' => "{$scheme}://{$host}",
            // Read by the prepend file.
            'MAPIT_HOST' => $host,
            'MAPIT_HOST_SCHEME' => $scheme,
            'MAPIT_HOST_PREPEND' => (string) ini_get('auto_prepend_file'),
            // What a shell exported must not stand in for what the prepend file sets.
            'HTTP_HOST' => false,
            'HTTPS' => false,
        ];
    }

    /**
     * This process loaded `.env` into its environment, and a child would inherit those
     * values as real variables, so `${APP_URL}` inside `.env` would keep the old host.
     * Removed here, the child reads the file again.
     *
     * @return array<string, false>
     */
    private function fromEnvironmentFile(): array
    {
        try {
            $path = $this->app->environmentFilePath();
            $values = is_file($path) ? Dotenv::parse((string) file_get_contents($path)) : [];
        } catch (Throwable) {
            return [];
        }

        $loaded = [];
        foreach ($values as $key => $value) {
            if (($_ENV[$key] ?? $_SERVER[$key] ?? null) === $value) {
                $loaded[$key] = false;
            }
        }

        return $loaded;
    }
}
