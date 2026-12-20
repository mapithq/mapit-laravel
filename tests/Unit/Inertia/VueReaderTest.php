<?php

use Mapit\Inertia\Scan\VueReader;

/** @return list<string> */
function vueAnchors(string $markup, string $script = ''): array
{
    return array_map(
        fn ($e) => "{$e->kind} {$e->method} {$e->targetKind} {$e->target}".($e->anchor === null ? '' : " a:{$e->anchor}").($e->unfollowed ? ' unfollowed' : ''),
        VueReader::read("<script setup>\n{$script}\n</script>\n\n<template>\n{$markup}\n</template>\n"),
    );
}

it('reads the href of a plain anchor as that of a Link', function (string $markup, array $elements) {
    expect(vueAnchors($markup))->toBe($elements);
})->with([
    'literal' => ['<a href="/orders">Orders</a>', ['link GET literal /orders a:href']],
    'relative' => ['<a href="settings">S</a>', ['link GET literal settings a:href']],
    'pattern' => ['<a :href="`/orders/${id}`">O</a>', ['link GET pattern /orders/{} a:href']],
    'route()' => ['<a :href="route(\'orders.index\')">O</a>', ['link GET route route:orders.index a:href']],
    'dynamic' => ['<a :href="item.url">O</a>', ['link GET dynamic {item.url} a:href']],
    'external' => ['<a href="https://example.com">O</a>', []],
    'protocol relative' => ['<a href="//example.com/x">O</a>', []],
    'mail' => ['<a href="mailto:hello@example.com">O</a>', []],
    'fragment' => ['<a href="#top">O</a>', []],
    'script url' => ['<a href="javascript:void(0)">O</a>', []],
    'empty' => ['<a href="">O</a>', []],
    'no href' => ['<a name="top">O</a>', []],
]);
