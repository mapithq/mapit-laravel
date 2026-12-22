<?php

use Mapit\Support\ProjectFiles;

function tempApp(array $files): string
{
    $root = sys_get_temp_dir().'/mapit-app-'.bin2hex(random_bytes(4));
    foreach ($files as $path) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", "<?php\n");
    }
    @mkdir($root, 0777, true);

    return $root;
}

function removeTree(string $dir): void
{
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    ) as $item) {
        $path = $item->getPathname();
        if ($item->isLink()) {
            // A directory symlink is removed with rmdir() on Windows, unlink() everywhere else.
            PHP_OS_FAMILY === 'Windows' && is_dir($path) ? rmdir($path) : unlink($path);
        } elseif ($item->isDir()) {
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

it('finds the relevant files of the shop fixture, sorted, relative to the root', function () {
    $files = ProjectFiles::for(__DIR__.'/../../Fixtures/apps/shop');

    expect($files->routes())->toBe(['routes/api.php', 'routes/console.php', 'routes/web.php'])
        ->and($files->app())->toHaveCount(19)
        ->and($files->app())->toContain('app/Http/Controllers/CheckoutController.php', 'app/Services/OrderService.php')
        ->and($files->migrations())->toHaveCount(4)
        ->and($files->migrations()[0])->toBe('database/migrations/0001_01_01_000000_create_users_table.php')
        ->and($files->views())->toBe([
            'resources/views/checkout.blade.php',
            'resources/views/layouts/app.blade.php',
            'resources/views/partials/cart-summary.blade.php',
            'resources/views/products/index.blade.php',
            'resources/views/products/show.blade.php',
        ])
        ->and($files->all())->toHaveCount(31)
        ->and($files->all())->not->toContain('bootstrap/app.php')
        ->and($files->all())->not->toContain('EXPECTED.md');
});

it('never lists vendor, node_modules, storage or .git, at any depth', function () {
    $root = tempApp([
        'app/Keep.php',
        'app/vendor/Skip.php',
        'app/Sub/node_modules/Skip.php',
        'app/storage/Skip.php',
        'app/.git/Skip.php',
        'routes/web.php',
        'resources/views/home.blade.php',
        'resources/views/vendor/pkg/skip.blade.php',
        'database/migrations/storage/skip.php',
    ]);

    $files = ProjectFiles::for($root);

    expect($files->all())->toBe([
        'app/Keep.php',
        'resources/views/home.blade.php',
        'routes/web.php',
    ]);

    removeTree($root);
});

it('keeps Blade templates out of the PHP lists', function () {
    $root = tempApp(['app/Real.php', 'app/odd.blade.php', 'resources/views/a.blade.php', 'resources/views/b.php']);

    $files = ProjectFiles::for($root);

    expect($files->app())->toBe(['app/Real.php'])
        ->and($files->views())->toBe(['resources/views/a.blade.php', 'resources/views/b.php'])
        ->and($files->viewNames())->toBe(['a' => 'resources/views/a.blade.php', 'b' => 'resources/views/b.php']);

    removeTree($root);
});

it('returns empty lists for missing folders', function () {
    $root = tempApp([]);

    $files = ProjectFiles::for($root);

    expect($files->all())->toBe([])
        ->and($files->routes())->toBe([]);

    removeTree($root);
});

it('does not follow symlinks', function () {
    $outside = tempApp(['Outside.php']);
    $root = tempApp(['app/Keep.php']);
    if (! @symlink($outside, "{$root}/app/linked") || ! @symlink("{$outside}/Outside.php", "{$root}/app/link.php")) {
        removeTree($root);
        removeTree($outside);
        $this->markTestSkipped('Creating symlinks needs elevated rights on Windows.');
    }

    expect(ProjectFiles::for($root)->app())->toBe(['app/Keep.php']);

    removeTree($root);
    removeTree($outside);
});

it('reads files relative to the root and refuses to leave it', function () {
    $files = ProjectFiles::for(__DIR__.'/../../Fixtures/apps/shop');

    expect($files->read('routes/web.php'))->toContain('Route::')
        ->and($files->path('routes/web.php'))->toEndWith('/shop/routes/web.php')
        ->and(fn () => $files->read('../../../composer.json'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $files->read('/etc/passwd'))->toThrow(InvalidArgumentException::class);
});

it('rejects a root that is not a directory', function () {
    ProjectFiles::for('/definitely/not/here');
})->throws(InvalidArgumentException::class);

it('shares parsed files and keeps only the most recently used', function () {
    $root = sys_get_temp_dir().'/mapit-ast-'.bin2hex(random_bytes(6));
    mkdir($root.'/app', 0755, true);
    $count = ProjectFiles::AST_CACHE + 1;
    for ($i = 0; $i < $count; $i++) {
        file_put_contents("{$root}/app/C{$i}.php", "<?php class C{$i} {}");
    }
    $files = ProjectFiles::for($root);

    $first = $files->stmts('app/C0.php');
    expect($files->stmts('app/C0.php')[0])->toBe($first[0]);

    for ($i = 1; $i < $count; $i++) {
        $files->stmts("app/C{$i}.php");
    }

    // C0 was pushed out, so it is parsed again.
    expect($files->stmts('app/C0.php')[0])->not->toBe($first[0]);
});

it('returns what it can of a file with a syntax error', function () {
    $root = sys_get_temp_dir().'/mapit-ast-'.bin2hex(random_bytes(6));
    mkdir($root.'/app', 0755, true);
    file_put_contents($root.'/app/Broken.php', '<?php class Broken { public function a( }');

    expect(ProjectFiles::for($root)->stmts('app/Broken.php'))->toBeArray();
});
