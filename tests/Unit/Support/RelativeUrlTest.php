<?php

use Mapit\Support\RelativeUrl;

it('resolves a reference as a browser does', function (string $base, string $reference, string $path) {
    expect(RelativeUrl::resolve($base, $reference))->toBe($path);
})->with([
    ['/{locale}/v2/products', 'contact-us', '/{locale}/v2/contact-us'],
    ['/{locale}/v2/products', './contact-us', '/{locale}/v2/contact-us'],
    ['/{locale}/v2/products', '../faq', '/{locale}/faq'],
    ['/{locale}/v2/products', '../../../../faq', '/faq'],
    ['/orders/{order}', 'edit', '/orders/edit'],
    ['/orders', 'orders/new/', '/orders/new'],
    ['/a/b/c', '.', '/a/b'],
    ['/a/b/c', '..', '/a'],
    ['/a/b', '%2e%2E/x', '/x'],
    ['/a/b', 'x?page=2#top', '/a/x'],
    ['/a/b', '?page=2', '/a/b'],
    ['/a/b', '', '/a/b'],
    ['/a/b', '/x/./y/../z', '/x/z'],
    ['/a/b', 'x\\y', '/a/x/y'],
    ['/', 'faq', '/faq'],
]);
