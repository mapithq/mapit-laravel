<?php

namespace Mapit;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Mapit\Commands\DoctorCommand;
use Mapit\Commands\ImpactCommand;
use Mapit\Commands\ScanCommand;
use Mapit\Routes\HostRoutes;
use Mapit\Routes\HostRunner;
use Mapit\Routes\StaticFallback;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Throwable;

class MapitServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        // Zero-config by design: no config file, migrations or views are published.
        $package
            ->name('mapit')
            ->hasCommands([ScanCommand::class, DoctorCommand::class, ImpactCommand::class]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(HostRoutes::class);
        $this->app->singleton(StaticFallback::class);
        $this->app->bind(Scanner::class, static fn (Application $app): Scanner => Scanner::forApplication($app));
        $this->reportHostRunCrash();
    }

    /**
     * In a `--host` child process (ADR 0042), records why the app failed to boot: the
     * parent cannot tell the exception from the printed output. Registered here because
     * package providers register before the app's own.
     */
    private function reportHostRunCrash(): void
    {
        $result = getenv(HostRunner::RESULT);
        if ($result === false || $result === '') {
            return;
        }

        $root = $this->app->basePath();
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler) use ($result, $root): void {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(static function (Throwable $e) use ($result, $root): void {
                    HostRunner::writeError($result, $e, $root);
                });
            }
        });
    }
}
