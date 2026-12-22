<?php

use Mapit\Scanner;

const DOCTOR_FIXTURE = __DIR__.'/../../Fixtures/apps/doctor';

function doctorProblems(): array
{
    static $problems = null;

    return $problems ??= Scanner::staticOnly()->scan(DOCTOR_FIXTURE)->metadata['problems'];
}

/** `code severity file:line` for each problem, in report order. */
function doctorSummary(): array
{
    return array_map(static fn (array $p): string => "{$p['code']} {$p['severity']} {$p['file']}:{$p['line']}", doctorProblems());
}

function doctorProblem(string $code, string $file): array
{
    $found = array_values(array_filter(doctorProblems(), static fn (array $p): bool => $p['code'] === $code && $p['file'] === $file));
    expect($found)->toHaveCount(1);

    return $found[0];
}

it('finds every planted problem, most severe first, and nothing else', function () {
    expect(doctorSummary())->toBe([
        'broken_link high resources/views/home.blade.php:3',
        'missing_auth medium routes/web.php:21',
        'missing_csrf medium resources/views/posts/show.blade.php:5',
        'model_without_migration medium app/Models/Tag.php:7',
        'unresolved medium app/Http/Controllers/PostController.php:36',
        'orphaned_route low routes/web.php:12',
        'table_without_model low database/migrations/2026_01_01_000003_create_audit_logs_table.php:11',
        'unrouted_action low app/Http/Controllers/PostController.php:39',
        'unrouted_action low app/Http/Controllers/ReportController.php:5',
    ]);
});

it('gives each problem a message, a fix and the node it is about', function () {
    $broken = doctorProblem('broken_link', 'resources/views/home.blade.php');

    expect($broken['message'])->toContain("route('posts.archive')", 'Archive')
        ->and($broken['fix'])->not->toBeEmpty()
        ->and($broken['node'])->toStartWith('ui_element:');

    foreach (doctorProblems() as $problem) {
        expect($problem)->toHaveKeys(['code', 'severity', 'message', 'file', 'line', 'fix'])
            ->and($problem['fix'])->not->toBe('');
    }
});

it('names the siblings that have auth when a route lacks it', function () {
    $problem = doctorProblem('missing_auth', 'routes/web.php');

    expect($problem['message'])->toContain('DELETE /account', 'AccountController', 'auth')
        ->and($problem['node'])->toBe('route:DELETE:/account');
});

it('accepts @csrf, a _token input and csrf_field() as the token', function () {
    $forms = array_filter(doctorProblems(), static fn (array $p): bool => $p['code'] === 'missing_csrf');

    expect(array_column($forms, 'file'))->toBe(['resources/views/posts/show.blade.php']);
});

it('reports a whole controller once when none of it is routed', function () {
    expect(doctorProblem('unrouted_action', 'app/Http/Controllers/ReportController.php')['message'])->toContain('ReportController', 'no route')
        ->and(doctorProblem('unrouted_action', 'app/Http/Controllers/PostController.php')['message'])->toContain('export');
});

it('leaves out the entry page, api routes, framework tables and pivot tables', function () {
    $nodes = array_column(doctorProblems(), 'node');

    expect($nodes)->not->toContain('route:GET:/')
        ->not->toContain('route:GET:/api/status')
        ->not->toContain('table:cache')
        ->not->toContain('table:post_tag');
});

it('does not report a link to a static file as a missing route', function () {
    $messages = implode("\n", array_column(doctorProblems(), 'message'));
    $entries = Scanner::staticOnly()->scan(DOCTOR_FIXTURE)->metadata['unresolved'];

    expect($messages)->not->toContain('/images/logo.png')
        ->and(json_encode($entries))->not->toContain('/images/logo.png');
});
