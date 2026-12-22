<?php

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Mapit\Extractors\RouteExtractor;
use Mapit\Graph\Graph;
use Mapit\Routes\RouteAction;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Routes\StaticFallback;
use Mapit\Support\ProjectFiles;
use Mapit\Tests\Support\Runtime\RuntimeController;

/*
 * Runtime mode against the `unreadable-routes` fixture (ADR 0034): the booted router has the env domain
 * resolved and the prefix of this machine; the static route gives the id its spelling, and its file and line.
 */

/** Registers what the fixture's routes become in a booted app: the env domain has a value here, the prefix is `fr`. */
function bootUnreadableRoutes(): Graph
{
    Route::view('/login', 'login')->name('login');
    Route::domain('reports.example.test')->name('reports.')->group(function () {
        Route::view('/login', 'reports-login')->name('login');
        Route::view('/reports', 'reports')->name('index');
    });
    Route::name('reports.')->group(function () {
        // `REPORTS_DOMAIN` is empty on this machine: a route with no domain
        Route::view('/summary', 'summary')->name('summary');
    });
    Route::prefix('fr')->group(function () {
        Route::view('/offers', 'offers')->name('offers');
        Route::prefix('v2')->group(fn () => Route::view('/plans', 'plans')->name('plans'));
    });

    return scanBooted();
}

/** Scans the fixture with whatever the test registered on the booted router. */
function scanBooted(): Graph
{
    $fixture = __DIR__.'/../../Fixtures/apps/unreadable-routes';
    $graph = new Graph;
    (new RouteExtractor(new RuntimeRouteReader(app()->make('router'), dirname($fixture), fallback: StaticFallback::off())))->extract(ProjectFiles::for($fixture), $graph);

    return $graph;
}

it('gives an env domain the same id in runtime mode as in static mode, and keeps the static line', function () {
    $graph = bootUnreadableRoutes();

    expect($graph->node('route:GET:env(REPORTS_DOMAIN)/login'))->not->toBeNull()
        ->and($graph->node('route:GET:env(REPORTS_DOMAIN)/login')->line)->toBe(8)
        ->and($graph->node('route:GET:env(REPORTS_DOMAIN)/login')->meta)->toMatchArray(['domain' => 'env(REPORTS_DOMAIN)', 'domain_source' => 'env:REPORTS_DOMAIN'])
        ->and($graph->node('route:GET:reports.example.test/login'))->toBeNull()
        ->and($graph->node('route:GET:/login')->line)->toBe(5);
});

it('matches an env domain route that has no domain at run time, when it is the only fit', function () {
    $graph = bootUnreadableRoutes();

    expect($graph->node('route:GET:env(REPORTS_DOMAIN)/summary'))->not->toBeNull()
        ->and($graph->node('route:GET:/summary'))->toBeNull();
});

it('gives a route with an unreadable prefix its static id, not the prefix of this machine', function () {
    $graph = bootUnreadableRoutes();

    expect($graph->node('route:GET:/{?}/offers'))->not->toBeNull()
        ->and($graph->node('route:GET:/{?}/offers')->meta)->toMatchArray(['uri_unreadable' => true, 'prefix_source' => 'expression'])
        ->and($graph->node('route:GET:/{?}/offers')->line)->toBe(36)
        ->and($graph->node('route:GET:/{?}/v2/plans'))->not->toBeNull()
        ->and($graph->node('route:GET:/fr/offers'))->toBeNull()
        ->and($graph->node('route:GET:/fr/v2/plans'))->toBeNull();
});

it('does not give unrelated unnamed routes the file and line of an unnamed unreadable-prefix route', function () {
    // The fixture has `Route::prefix(Locale::prefix())->get('/', fn)`, unnamed.
    Route::get('/p1', fn () => 'one');
    Route::get('/p2/x', fn () => 'two');
    Route::get('/p3', fn () => 'three');

    $graph = scanBooted();

    foreach (['route:GET:/p1', 'route:GET:/p2/x', 'route:GET:/p3'] as $id) {
        expect($graph->node($id))->not->toBeNull()
            ->and($graph->node($id)->meta)->not->toHaveKey('uri_unreadable')
            ->and($graph->node($id)->file)->not->toBe('routes/web.php');
    }
    expect($graph->node('route:GET:/{?}'))->toBeNull();
});

it('does not match through an unreadable prefix when the booted route has no name', function () {
    // Same controller method and a fitting URI: without a name that is not enough to say it is the same route.
    Route::get('/fr/ctl', [RuntimeController::class, 'index']);

    $graph = scanBooted();

    expect($graph->node('route:GET:/fr/ctl'))->not->toBeNull()
        ->and($graph->node('route:GET:/{?}/ctl'))->toBeNull();
});

it('does not match a named closure at another file and line, and compares closures by both', function () {
    // The static `/{?}/clos` is a closure in routes/web.php; this one has the same name and a fitting URI.
    Route::get('/fr/clos', fn () => 'ok')->name('clos');

    $graph = scanBooted();

    expect($graph->node('route:GET:/fr/clos'))->not->toBeNull()
        ->and($graph->node('route:GET:/{?}/clos'))->toBeNull();

    $same = new ReflectionMethod(RuntimeRouteReader::class, 'sameAction');
    $reader = new RuntimeRouteReader(app()->make('router'), __DIR__);
    $at = fn (string $file, int $line) => RouteAction::closure($file, $line);

    expect($same->invoke($reader, $at('routes/web.php', 10), $at('routes/web.php', 10)))->toBeTrue()
        ->and($same->invoke($reader, $at('routes/web.php', 10), $at('routes/web.php', 11)))->toBeFalse()
        ->and($same->invoke($reader, $at('routes/web.php', 10), $at('routes/api.php', 10)))->toBeFalse();
});

it('does not match through an unreadable prefix when the actions differ', function () {
    // Same name and a fitting URI, but a closure where the static route has a controller.
    Route::get('/fr/shared', fn () => 'ok')->name('shared');

    $graph = scanBooted();

    expect($graph->node('route:GET:/fr/shared'))->not->toBeNull()
        ->and($graph->node('route:GET:/{?}/shared'))->toBeNull();
});

it('matches through an unreadable prefix when the name and the action agree', function () {
    Route::get('/fr/shared', [RuntimeController::class, 'index'])->name('shared');

    $graph = scanBooted();

    expect($graph->node('route:GET:/{?}/shared'))->not->toBeNull()
        ->and($graph->node('route:GET:/{?}/shared')->line)->toBe(63)
        ->and($graph->node('route:GET:/fr/shared'))->toBeNull();
});

it('gives neither of two booted routes the same static route', function () {
    // `foreach ($locales as $locale) Route::prefix($locale)->...`: two booted routes, one static line.
    Route::get('/fr/shared', [RuntimeController::class, 'index'])->name('shared');
    Route::get('/x/y/shared', [RuntimeController::class, 'index'])->name('shared');

    $graph = scanBooted();

    expect($graph->node('route:GET:/fr/shared'))->not->toBeNull()
        ->and($graph->node('route:GET:/x/y/shared'))->not->toBeNull()
        ->and($graph->node('route:GET:/{?}/shared'))->toBeNull();
});

it('does not give a booted route the static route another booted route already has by id', function () {
    Route::get('/login', [RuntimeController::class, 'index'])->name('login');
    Route::get('/fr/login', [RuntimeController::class, 'index'])->name('login');

    $graph = scanBooted();

    expect($graph->node('route:GET:/login')->line)->toBe(5)
        ->and($graph->node('route:GET:/fr/login'))->not->toBeNull();
});

it('keeps the vendor flag of a route matched through the fallback', function () {
    Route::get('/fr/vendor-thing', [Controller::class, 'getMiddleware'])->name('vendor.thing');

    $graph = scanBooted();

    expect($graph->node('route:GET:/{?}/vendor-thing')->meta)->toMatchArray(['vendor' => true, 'package' => 'laravel/framework'])
        ->and($graph->node('route:GET:/{?}/vendor-thing')->line)->toBe(64);
});

it('does not match by id when both routes are named and the names differ', function () {
    // The fixture's `/login` is named `login`; this booted `/login` is another route.
    Route::get('/login', [RuntimeController::class, 'index'])->name('auth.login');

    $login = scanBooted()->node('route:GET:/login');

    expect($login->meta['name'])->toBe('auth.login')
        ->and($login->file)->toBeNull()
        ->and($login->evidence[0]->file)->toEndWith('tests/Support/Runtime/RuntimeController.php')
        ->and($login->evidence[0]->line)->toBe(7);
});

it('matches each of two routes with the same tail to the static route of its own prefix source', function () {
    Route::view('/admin/settings', 'admin-settings')->name('admin.settings');
    Route::view('/account/settings', 'account-settings')->name('account.settings');
    Route::domain('first.example.test')->group(fn () => Route::view('/panel', 'first-panel')->name('first.panel'));
    Route::domain('second.example.test')->group(fn () => Route::view('/panel', 'second-panel')->name('second.panel'));

    $graph = scanBooted();

    expect($graph->node('route:GET:/{config(admin.prefix)}/settings')->line)->toBe(79)
        ->and($graph->node('route:GET:/{config(account.prefix)}/settings')->line)->toBe(82)
        ->and($graph->node('route:GET:env(FIRST_DOMAIN)/panel')->line)->toBe(86)
        ->and($graph->node('route:GET:env(SECOND_DOMAIN)/panel')->line)->toBe(89)
        ->and($graph->node('route:GET:/admin/settings'))->toBeNull()
        ->and($graph->node('route:GET:first.example.test/panel'))->toBeNull();
});

it('finds the package of a vendor file on a Windows path', function () {
    $vendorOf = new ReflectionMethod(RuntimeRouteReader::class, 'vendorOf');
    $reader = new RuntimeRouteReader(app()->make('router'), __DIR__);

    expect($vendorOf->invoke($reader, 'D:/a/app/vendor/laravel/framework/src/Illuminate/Routing/Controller.php'))->toBe(['package' => 'laravel/framework'])
        ->and($vendorOf->invoke($reader, 'D:\\a\\app\\vendor\\laravel\\framework\\src\\Controller.php'))->toBe(['package' => 'laravel/framework'])
        ->and($vendorOf->invoke($reader, 'C:/elsewhere/Controller.php'))->toBe(['package' => null])
        ->and($vendorOf->invoke($reader, 'vendor/acme/pkg/src/Controller.php'))->toBe(['package' => 'acme/pkg'])
        ->and($vendorOf->invoke($reader, 'app/Http/Controllers/OrderController.php'))->toBeNull();
});
