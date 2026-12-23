<?php

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Mapit\Routes\RouteOrigins;
use Mapit\Routes\TracingRouteCollection;

function bareRouter(): Router
{
    $container = new Container;

    return new Router(new Dispatcher($container), $container);
}

/** The same routes registered on a router: a domain route, overlapping URIs, a repeated one and a fallback. */
function registerShopRoutes(Router $router): void
{
    $router->get('orders/{order}', fn () => 'show')->name('orders.show');
    $router->get('orders/create', fn () => 'create')->name('orders.create');
    $router->domain('panel.shop.test')->group(function () use ($router): void {
        $router->get('orders/{order}', fn () => 'panel')->name('panel.orders.show');
    });
    $router->get('orders', fn () => 'first');
    $router->get('orders', fn () => 'second')->name('orders.index');
    $router->resource('items', 'ItemController')->only(['index', 'show']);
    $router->fallback(fn () => 'none');
}

/** @return list<string> what each URL matches, and what each name points at */
function routing(Router $router): array
{
    $router->getRoutes()->refreshNameLookups();
    $result = [];
    foreach (['http://x.test/orders/create', 'http://x.test/orders/1', 'http://panel.shop.test/orders/1', 'http://x.test/orders', 'http://x.test/items/2', 'http://x.test/nothing'] as $url) {
        $route = $router->getRoutes()->match(Request::create($url));
        $result[] = $url.' => '.$route->uri().' '.$route->getName().' '.($route->getAction('domain') ?? '');
    }
    foreach (['orders.show', 'panel.orders.show', 'orders.index', 'items.show'] as $name) {
        $result[] = $name.' => '.$router->getRoutes()->getByName($name)?->uri();
    }

    return $result;
}

function tracing(Router $router): RouteOrigins
{
    $origins = new RouteOrigins(dirname(__DIR__, 3), null);
    $origins->install($router);

    return $origins;
}

it('keeps matching order and named routes as the plain collection has them', function () {
    $plain = bareRouter();
    registerShopRoutes($plain);

    $early = bareRouter();
    tracing($early);
    registerShopRoutes($early);

    $late = bareRouter();
    registerShopRoutes($late);
    tracing($late);

    expect($early->getRoutes())->toBeInstanceOf(TracingRouteCollection::class)
        ->and($late->getRoutes())->toBeInstanceOf(TracingRouteCollection::class)
        ->and(routing($early))->toBe(routing($plain))
        ->and(routing($late))->toBe(routing($plain));
});

it('records the line of each route added, and none for those copied', function () {
    $router = bareRouter();
    $router->domain('panel.shop.test')->group(fn () => $router->get('a', fn () => 'a'));
    $router->get('b', fn () => 'b');
    $origins = tracing($router);
    $line = __LINE__ + 1;
    $new = $router->get('c', fn () => 'c');

    $copied = $router->getRoutes()->getRoutes();

    expect($copied)->toHaveCount(3)
        ->and($origins->of($new)['registered_at'])->toBe(['file' => 'tests/Unit/Routes/TracingRouteCollectionTest.php', 'line' => $line])
        ->and($origins->of($copied[0]))->toBeNull()
        ->and($origins->of($copied[1]))->toBeNull();
});

it('leaves another kind of collection in place', function () {
    $router = bareRouter();
    $own = new class extends RouteCollection {};
    $router->setRoutes($own);

    $origins = tracing($router);

    expect($router->getRoutes())->toBe($own)
        ->and($origins->installed())->toBeFalse();
});
