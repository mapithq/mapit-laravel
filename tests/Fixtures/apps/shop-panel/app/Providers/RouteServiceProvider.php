<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->routes(function () {
            if (request()->getHost() === config('shop.panel_host')) {
                $this->mapPanelRoutes();
            } else {
                $this->mapStorefrontRoutes();
            }
        });
    }

    protected function mapPanelRoutes(): void
    {
        Route::middleware('web')
            ->group(base_path('routes/panel.php'));
    }

    protected function mapStorefrontRoutes(): void
    {
        Route::middleware('web')
            ->group(base_path('routes/storefront.php'));
    }
}
