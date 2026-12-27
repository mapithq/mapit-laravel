<?php

use Illuminate\Support\Facades\Route;

function shopView(string $view, array $data = [])
{
    return view('shop.'.$view, $data);
}

function shopViewIf(string $view)
{
    if (request()->ajax()) {
        return view('shop.'.$view)->render();
    }

    return '';
}

function shopRoute(string $name, $params = []): string
{
    return Route::has('orders.'.$name) ? route('orders.'.$name, $params) : '';
}
