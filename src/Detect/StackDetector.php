<?php

namespace Mapit\Detect;

/**
 * Reads the target app's `composer.json`, `composer.lock` and `package.json` and
 * describes its stack. Detection only: no config, nothing executed. A missing or
 * malformed manifest counts as empty, so one bad file never aborts a scan.
 */
final class StackDetector
{
    public function detect(string $root): Stack
    {
        $root = rtrim($root, '/\\');

        $composer = $this->readJson($root.'/composer.json');
        $lock = $this->readJson($root.'/composer.lock');
        $package = $this->readJson($root.'/package.json');

        $php = $this->keys($composer, ['require', 'require-dev']);
        $js = $this->keys($package, ['dependencies', 'devDependencies']);

        [$version, $major] = $this->version('laravel/framework', $composer, $lock);
        [, $filament] = $this->version('filament/filament', $composer, $lock);
        [, $inertia] = $this->version('inertiajs/inertia-laravel', $composer, $lock);
        $clients = $this->inertiaClients($js);
        [, $livewire] = $this->version('livewire/livewire', $composer, $lock);

        return new Stack(
            laravelVersion: $version,
            laravelMajor: $major,
            hasLivewire: isset($php['livewire/livewire']),
            hasFilament: isset($php['filament/filament']),
            hasInertia: isset($php['inertiajs/inertia-laravel']) || $this->hasPrefix($js, '@inertiajs/'),
            hasVue: isset($js['vue']) || isset($js['@inertiajs/vue3']),
            hasReact: isset($js['react']) || isset($js['@inertiajs/react']),
            frontendTool: $this->frontendTool($js),
            filamentMajor: $filament,
            hasInertiaServer: isset($php['inertiajs/inertia-laravel']),
            inertiaMajor: $inertia,
            hasSvelte: isset($js['svelte']) || in_array('svelte', $clients, true),
            inertiaClients: $clients,
            livewireMajor: $livewire,
        );
    }

    /**
     * Which Inertia client packages `package.json` lists, current and legacy names.
     *
     * @param  array<string, true>  $js
     * @return list<string>
     */
    private function inertiaClients(array $js): array
    {
        $packages = [
            'vue3' => ['@inertiajs/vue3'],
            'vue2' => ['@inertiajs/vue2', '@inertiajs/inertia-vue'],
            'react' => ['@inertiajs/react', '@inertiajs/inertia-react'],
            'svelte' => ['@inertiajs/svelte', '@inertiajs/inertia-svelte'],
        ];

        $found = [];
        foreach ($packages as $client => $names) {
            foreach ($names as $name) {
                if (isset($js[$name])) {
                    $found[] = $client;

                    break;
                }
            }
        }

        return $found;
    }

    /** @return array{0: ?string, 1: ?int} */
    private function version(string $name, array $composer, array $lock): array
    {
        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
            if (is_array($package) && ($package['name'] ?? null) === $name && is_string($package['version'] ?? null)) {
                $version = ltrim($package['version'], 'vV');

                return [$version, $this->lowestMajor($version)];
            }
        }

        $constraint = $composer['require'][$name] ?? null;
        if (! is_string($constraint)) {
            return [null, null];
        }

        return [$constraint, $this->lowestMajor($constraint)];
    }

    /** `^11.0||^12.0` → 11, `>=10 <12` → 10, `*` → null. */
    private function lowestMajor(string $constraint): ?int
    {
        $majors = [];
        foreach (preg_split('/\|\|?/', $constraint) ?: [] as $alternative) {
            if (preg_match('/\d+/', $alternative, $m)) {
                $majors[] = (int) $m[0];
            }
        }

        return $majors === [] ? null : min($majors);
    }

    /** @param array<string, true> $js */
    private function frontendTool(array $js): FrontendTool
    {
        return match (true) {
            isset($js['vite']) || isset($js['laravel-vite-plugin']) => FrontendTool::Vite,
            isset($js['laravel-mix']) => FrontendTool::Mix,
            isset($js['webpack']) => FrontendTool::Webpack,
            default => FrontendTool::None,
        };
    }

    /**
     * Package names found under any of the given sections.
     *
     * @param  list<string>  $sections
     * @return array<string, true>
     */
    private function keys(array $manifest, array $sections): array
    {
        $names = [];
        foreach ($sections as $section) {
            if (is_array($manifest[$section] ?? null)) {
                foreach (array_keys($manifest[$section]) as $name) {
                    $names[(string) $name] = true;
                }
            }
        }

        return $names;
    }

    /** @param array<string, true> $names */
    private function hasPrefix(array $names, string $prefix): bool
    {
        foreach ($names as $name => $_) {
            if (str_starts_with((string) $name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $contents = is_file($path) ? @file_get_contents($path) : false;
        if ($contents === false) {
            return [];
        }

        $data = json_decode($contents, true);

        return is_array($data) ? $data : [];
    }
}
