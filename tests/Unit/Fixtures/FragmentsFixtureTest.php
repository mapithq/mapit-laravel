<?php

use PhpParser\ParserFactory;

/*
 * Guards the `fragments` fixture and its ground truth (EXPECTED.md) against rot.
 * It does not check that EXPECTED.md is *correct*, only that it still points at
 * real code, and that no render call or script request was left out of it.
 * EXPECTED.md states the result of later steps, so nothing here scans the app.
 */

const FRAGMENTS_FIXTURE = __DIR__.'/../../Fixtures/apps/fragments';

/** A Windows checkout has CRLF line endings, where `$` in a `/m` pattern never matches. */
function fragmentsExpected(): string
{
    return str_replace("\r\n", "\n", file_get_contents(FRAGMENTS_FIXTURE.'/EXPECTED.md'));
}

function fragmentsLine(string $path, int $line): string
{
    return file(FRAGMENTS_FIXTURE.'/'.$path, FILE_IGNORE_NEW_LINES)[$line - 1] ?? '';
}

/** @return array<string, string> path relative to the fixture => full path */
function fragmentsFiles(string $directory, string $suffix): array
{
    $files = [];
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FRAGMENTS_FIXTURE.'/'.$directory, FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $file) {
        if (str_ends_with($file->getFilename(), $suffix)) {
            $files[str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(FRAGMENTS_FIXTURE) + 1))] = $file->getPathname();
        }
    }

    return $files;
}

it('contains only PHP that parses', function () {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $files = array_filter(fragmentsFiles('', '.php'), static fn (string $path): bool => ! str_ends_with($path, '.blade.php'), ARRAY_FILTER_USE_KEY);

    expect(count($files))->toBeGreaterThan(8);
    foreach ($files as $path => $file) {
        expect($parser->parse(file_get_contents($file)))->toBeArray("{$path} did not parse");
    }
});

it('has an EXPECTED.md whose file:line references point at real lines', function () {
    preg_match_all('/([\w.\/-]+\.(?:php|json)):(\d+)/', fragmentsExpected(), $matches, PREG_SET_ORDER);
    expect($matches)->not->toBeEmpty();

    foreach ($matches as [$ref, $path, $line]) {
        expect(is_file(FRAGMENTS_FIXTURE.'/'.$path))->toBeTrue("EXPECTED.md references missing file {$path}");
        expect(trim(fragmentsLine($path, (int) $line)))->not->toBe('', "EXPECTED.md reference {$ref} points at a blank or missing line");
    }
});

it('points every renders edge at a line that renders a view', function () {
    preg_match_all('/^\| `(?:ca:|service:)[^`]*` \| `[\w.-]+` \|.*`([\w.\/-]+\.php):(\d+)` \|[^|]*\|$/m', fragmentsExpected(), $matches, PREG_SET_ORDER);
    expect(count($matches))->toBe(16);

    foreach ($matches as [, $path, $line]) {
        expect(fragmentsLine($path, (int) $line))->toMatch('/view\(|View::make\(|shopView\(/', "{$path}:{$line} renders nothing");
    }
});

it('points every script element at a line that makes a request', function () {
    preg_match_all('/^\| `ui:[\w.-]+:script:[^`]*` \|.*`([\w.\/-]+\.blade\.php):(\d+)` \| \d+ \|$/m', fragmentsExpected(), $matches, PREG_SET_ORDER);
    expect($matches)->not->toBeEmpty();

    foreach ($matches as [, $path, $line]) {
        expect(fragmentsLine($path, (int) $line))->toMatch('/fetch\(|axios\.|\$\.(get|post|ajax)\(|\.load\(/', "{$path}:{$line} makes no request");
    }
});

it('mentions every line of a view that makes a request or binds a handler', function () {
    $expected = fragmentsExpected();
    $seen = 0;

    foreach (fragmentsFiles('resources/views', '.blade.php') as $path => $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $index => $code) {
            if (preg_match('/fetch\(|axios\.|\$\.(get|post|ajax)\(|\.load\(|[Dd]ataTable\(|\.on\(|\.click\(|onclick|addEventListener/', $code) === 1) {
                $line = $index + 1;
                expect($expected)->toContain("`{$path}:{$line}`");
                $seen++;
            }
        }
    }

    expect($seen)->toBeGreaterThan(50);
});

it('mentions every view that an action or a service renders by name', function () {
    $expected = fragmentsExpected();
    $seen = 0;

    foreach ([...fragmentsFiles('app/Http', '.php'), ...fragmentsFiles('app/Services', '.php')] as $path => $file) {
        preg_match_all('/(?:view|View::make)\(\'([\w.-]+)\'/', file_get_contents($file), $matches);
        foreach ($matches[1] as $view) {
            expect($expected)->toContain("`{$view}`");
            $seen++;
        }
    }

    expect($seen)->toBeGreaterThan(12);
});
