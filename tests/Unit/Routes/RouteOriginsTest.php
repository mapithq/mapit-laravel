<?php

use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Mapit\Routes\RouteOrigins;

/** @return array<string, mixed> one backtrace frame, as `debug_backtrace()` gives it */
function frame(?string $file, int $line = 1, string $function = 'get', ?string $class = null): array
{
    return array_filter(['file' => $file, 'line' => $file === null ? null : $line, 'function' => $function, 'class' => $class]);
}

function fw(int $line = 1, string $function = 'add', ?string $class = null): array
{
    return frame('/srv/shop/vendor/laravel/framework/src/Illuminate/Routing/Router.php', $line, $function, $class);
}

function origins(string $base = '/srv/shop'): RouteOrigins
{
    return new RouteOrigins($base, '/srv/shop/artisan', '/opt/mapit/src');
}

it('takes the first frame outside the framework and Mapit as the registration site', function () {
    $site = origins()->site([
        frame('/opt/mapit/src/Routes/TracingRouteCollection.php', 20),
        fw(), fw(),
        frame('/srv/shop/routes/web.php', 9),
        fw(),
        frame('/srv/shop/artisan', 16),
    ]);

    expect($site)->toBe(['registered_at' => ['file' => 'routes/web.php', 'line' => 9], 'registered_in_vendor' => false]);
});

it('keeps up to three further app frames, nearest first', function () {
    $site = origins()->site([
        fw(), frame('/srv/shop/routes/modules/blog.php', 6), fw(), frame('/srv/shop/routes/web.php', 13),
        frame('/srv/shop/vendor/acme/tools/src/Loader.php', 8), frame('/srv/shop/app/A.php', 2),
        frame('/srv/shop/app/B.php', 3), frame('/srv/shop/app/C.php', 4),
    ]);

    expect($site['registered_at'])->toBe(['file' => 'routes/modules/blog.php', 'line' => 6])
        ->and($site['registered_via'])->toBe([
            ['file' => 'routes/web.php', 'line' => 13],
            ['file' => 'app/A.php', 'line' => 2],
            ['file' => 'app/B.php', 'line' => 3],
        ]);
});

it('says which package registered a route', function () {
    $site = origins()->site([
        fw(), frame('/srv/shop/vendor/acme/shopkit/routes/shopkit.php', 7), fw(),
        frame('/srv/shop/vendor/acme/shopkit/src/ShopkitServiceProvider.php', 11),
    ]);

    expect($site)->toBe([
        'registered_at' => ['file' => 'vendor/acme/shopkit/routes/shopkit.php', 'line' => 7],
        'registered_in_vendor' => true,
        'registered_package' => 'acme/shopkit',
    ]);
});

it('registers a macro route where the macro is called', function (string $class) {
    $site = origins()->site([
        fw(), fw(2, 'get', Router::class),
        frame('/srv/shop/app/Providers/AppServiceProvider.php', 14),
        fw(3, '{closure}'),
        fw(4, 'macroCall', $class),
        frame('/srv/shop/vendor/laravel/framework/src/Illuminate/Support/Facades/Facade.php', 5, '__call'),
        frame('/srv/shop/routes/web.php', 16, '__callStatic'),
    ]);

    expect($site)->toBe([
        'registered_at' => ['file' => 'routes/web.php', 'line' => 16],
        'registered_via' => [['file' => 'app/Providers/AppServiceProvider.php', 'line' => 14]],
        'registered_in_vendor' => false,
    ]);
})->with([[Router::class], [RouteRegistrar::class]]);

it('leaves a package macro body out of registered_via', function () {
    $site = origins()->site([
        fw(), frame('/srv/shop/vendor/acme/ui/src/Macros.php', 14), fw(3, 'macroCall', Router::class), frame('/srv/shop/routes/web.php', 4),
    ]);

    expect($site)->toBe(['registered_at' => ['file' => 'routes/web.php', 'line' => 4], 'registered_in_vendor' => false]);
});

it('credits the framework when nothing comes before the entry script', function () {
    $site = origins()->site([fw(), frame(null, 0, '{closure}'), fw(), frame('/srv/shop/artisan', 16), frame('/srv/shop/artisan', 16)]);

    expect($site)->toBe(['registered_by' => 'framework']);
});

it('does not guess when the backtrace was cut before a site', function () {
    expect(origins()->site([fw(), fw(), fw()], truncated: true))->toBeNull();
});

it('writes no absolute path for a site outside the app', function () {
    $elsewhere = origins()->site([fw(), frame('/home/x/shared/vendor/acme/kit/routes/kit.php', 3), frame('/home/x/other/boot.php', 2)]);

    expect($elsewhere['registered_at'])->toBe(['file' => 'vendor/acme/kit/routes/kit.php', 'line' => 3])
        ->and($elsewhere)->not->toHaveKey('registered_via')
        ->and(origins()->site([fw(), frame('/home/x/other/routes.php', 3)]))->toBeNull();
});

it('reads Windows paths', function () {
    $site = origins('D:\\a\\shop')->site([
        frame('D:\\a\\shop\\vendor\\laravel\\framework\\src\\Illuminate\\Routing\\Router.php'),
        frame('D:\\a\\shop\\routes\\web.php', 9),
    ]);

    expect($site['registered_at'])->toBe(['file' => 'routes/web.php', 'line' => 9]);
});

it('skips frames that are not in a file', function () {
    $site = origins()->site([fw(), frame('/srv/shop/routes/web.php(4) : eval()\'d code', 1), frame(null), frame('/srv/shop/routes/web.php', 4)]);

    expect($site['registered_at'])->toBe(['file' => 'routes/web.php', 'line' => 4]);
});

it('traces only the three Mapit commands', function (array $argv, bool $expected) {
    expect(RouteOrigins::isMapitCommand($argv))->toBe($expected);
})->with([
    [['artisan', 'mapit:scan'], true],
    [['artisan', 'mapit:doctor', '--fail-on=high'], true],
    [['artisan', '--env=testing', 'mapit:impact', 'x'], true],
    [['artisan', '--env', 'testing', 'mapit:scan'], true],
    [['artisan', 'queue:work'], false],
    [['artisan', 'route:list'], false],
    [['artisan', 'help', 'mapit:scan'], false],
    [['artisan'], false],
    [[], false],
]);
