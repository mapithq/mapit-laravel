<?php

use PhpParser\ParserFactory;

/*
 * Guards the `route-origins` fixture and its ground truth (EXPECTED.md) against rot.
 * It does not check that EXPECTED.md is *correct*, only that it still points at
 * real code: every `path:line` reference must name an existing, non-blank line.
 */

const ROUTE_ORIGINS_FIXTURE = __DIR__.'/../../Fixtures/apps/route-origins';

/** @return list<string> the fixture's PHP files, without the `shop-panel` app that lives beside them */
function routeOriginsPhpFiles(): array
{
    $files = [];
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROUTE_ORIGINS_FIXTURE, FilesystemIterator::SKIP_DOTS));
    foreach ($all as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(ROUTE_ORIGINS_FIXTURE) + 1));
        if (str_ends_with($relative, '.php') && ! str_ends_with($relative, '.blade.php') && ! str_starts_with($relative, 'shop-panel/')) {
            $files[] = $relative;
        }
    }
    sort($files);

    return $files;
}

it('contains only PHP that parses', function () {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();

    expect(routeOriginsPhpFiles())->not->toBeEmpty();
    foreach (routeOriginsPhpFiles() as $path) {
        expect($parser->parse(file_get_contents(ROUTE_ORIGINS_FIXTURE.'/'.$path)))->toBeArray("{$path} did not parse");
    }
});

it('has an EXPECTED.md whose file:line references point at real lines', function () {
    $expected = file_get_contents(ROUTE_ORIGINS_FIXTURE.'/EXPECTED.md');

    preg_match_all('/([\w.\/-]+\.(?:php|json)):(\d+)/', $expected, $matches, PREG_SET_ORDER);
    expect($matches)->not->toBeEmpty();

    foreach ($matches as [$ref, $path, $line]) {
        $file = ROUTE_ORIGINS_FIXTURE.'/'.$path;
        expect(is_file($file))->toBeTrue("EXPECTED.md references missing file {$path}");

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        expect(trim($lines[(int) $line - 1] ?? ''))
            ->not->toBe('', "EXPECTED.md reference {$ref} points at a blank or missing line");
    }
});
