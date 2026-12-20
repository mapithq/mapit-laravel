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

it('decides by the click handler what an anchor does', function (string $markup, array $elements) {
    $script = "function remove() { router.delete('/orders/1') }\nfunction track() { console.log('x') }";
    expect(vueAnchors($markup, $script))->toBe($elements);
})->with([
    'a visit replaces the href' => ['<a href="#" @click.prevent="remove">D</a>', ['link DELETE literal /orders/1 a:call']],
    'an inline visit' => ["<a href=\"/x\" @click=\"router.post('/orders')\">D</a>", ['link POST literal /orders a:call']],
    'a visit without an href' => ['<a @click="remove">D</a>', ['link DELETE literal /orders/1 a:call']],
    'cancelled' => ['<a href="/orders" @click.prevent>O</a>', []],
    'cancelled by the modifier' => ['<a href="/orders" @click.prevent="open = true">O</a>', []],
    'cancelled inline' => ['<a href="/orders" @click="$event.preventDefault()">O</a>', []],
    'a handler that may not cancel' => ['<a href="/orders" @click="track">O</a>', ['link GET literal /orders a:href unfollowed']],
    'an assignment' => ['<a href="/orders" v-on:click="open = true">O</a>', ['link GET literal /orders a:href unfollowed']],
    'stop only' => ['<a href="/orders" @click.stop>O</a>', ['link GET literal /orders a:href']],
    'another mouse button' => ['<a href="/orders" @click.middle.prevent="track">O</a>', ['link GET literal /orders a:href']],
]);
