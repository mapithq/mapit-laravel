<?php

namespace Acme\Shopkit;

use Illuminate\Support\ServiceProvider;

class ShopkitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/shopkit.php');
    }
}
