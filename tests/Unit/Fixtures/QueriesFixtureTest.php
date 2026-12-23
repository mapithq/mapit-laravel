<?php

use PhpParser\ParserFactory;

/*
 * Guards the `queries` fixture and its ground truth (EXPECTED.md) against rot.
 * It does not check that EXPECTED.md is *correct*, only that it still points at
 * real code: every `path:line` reference must name an existing, non-blank line,
 * an edge's line must call the edge's method, and no query may be left out.
 */

const QUERIES_FIXTURE = __DIR__.'/../../Fixtures/apps/queries';

/** A Windows checkout has CRLF line endings, where `$` in a `/m` pattern never matches. */
function queriesExpected(): string
{
    return str_replace("\r\n", "\n", file_get_contents(QUERIES_FIXTURE.'/EXPECTED.md'));
}

it('contains only PHP that parses', function () {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $files = new RegexIterator(
        new RecursiveIteratorIterator(new RecursiveDirectoryIterator(QUERIES_FIXTURE, FilesystemIterator::SKIP_DOTS)),
        '/(?<!\.blade)\.php$/',
    );

    $count = 0;
    foreach ($files as $file) {
        expect($parser->parse(file_get_contents($file->getPathname())))
            ->toBeArray("{$file->getPathname()} did not parse");
        $count++;
    }

    expect($count)->toBeGreaterThan(10);
});

it('has an EXPECTED.md whose file:line references point at real lines', function () {
    $expected = queriesExpected();

    preg_match_all('/([\w.\/-]+\.(?:php|json)):(\d+)/', $expected, $matches, PREG_SET_ORDER);
    expect($matches)->not->toBeEmpty();

    foreach ($matches as [$ref, $path, $line]) {
        $file = QUERIES_FIXTURE.'/'.$path;
        expect(is_file($file))->toBeTrue("EXPECTED.md references missing file {$path}");

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        expect(trim($lines[(int) $line - 1] ?? ''))
            ->not->toBe('', "EXPECTED.md reference {$ref} points at a blank or missing line");
    }
});

it('points every edge at a line that calls its method', function () {
    $expected = queriesExpected();

    preg_match_all('/^\| `[^`]*#\w+>(\w+)` \|.*`([\w.\/-]+\.php):(\d+)` \|$/m', $expected, $matches, PREG_SET_ORDER);
    expect($matches)->not->toBeEmpty();

    foreach ($matches as [, $method, $path, $line]) {
        $lines = file(QUERIES_FIXTURE.'/'.$path, FILE_IGNORE_NEW_LINES);
        expect($lines[(int) $line - 1])->toMatch('/(->|::)'.$method.'\(/', "{$path}:{$line} does not call {$method}()");
    }
});

it('mentions every line of the app that uses the database facades or a connection', function () {
    $expected = queriesExpected();
    $root = QUERIES_FIXTURE.'/app';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = 'app/'.str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) as $index => $code) {
            if (preg_match('/\b(DB|Schema)::|->db->/', $code) === 1) {
                $line = $index + 1;
                expect($expected)->toContain("`{$path}:{$line}`");
            }
        }
    }
});
