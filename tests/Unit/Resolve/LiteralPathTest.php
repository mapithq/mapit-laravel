<?php

use Mapit\Scanner;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/mapit-paths-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/routes", 0777, true);
    mkdir("{$this->root}/resources/views", 0777, true);
    file_put_contents("{$this->root}/routes/web.php", <<<'PHP'
        <?php

        use Illuminate\Support\Facades\Route;

        Route::get('login', fn () => 'x');
        Route::get('/', fn () => 'x');
        PHP);
});

afterEach(function () {
    foreach (['routes/web.php', 'resources/views/a.blade.php', '.env'] as $file) {
        @unlink("{$this->root}/{$file}");
    }
    foreach (['routes', 'resources/views', 'resources', ''] as $dir) {
        @rmdir("{$this->root}/{$dir}");
    }
});

/** @return list<string> the targets of a view with one link per href */
function linkTargets(string $root, array $hrefs): array
{
    file_put_contents("{$root}/resources/views/a.blade.php", implode("\n", array_map(fn ($h) => "<a href=\"{$h}\">x</a>", $hrefs)));

    return array_values(array_map(
        fn ($e) => $e->to,
        array_filter(Scanner::staticOnly()->scan($root)->graph->edges(), fn ($e) => $e->type->value === 'navigates_to'),
    ));
}

it('matches a literal path to its route however it is written', function (string $href) {
    file_put_contents("{$this->root}/.env", "APP_KEY=base64:nope\nAPP_URL=\"http://shop.test\"\n");

    expect(linkTargets($this->root, [$href]))->toBe(['route:GET:/login']);
})->with([
    '/login', '/login/', '/login?next=%2Fa', '/login#form', "{{ url('login') }}",
    'http://shop.test/login', 'https://shop.test/login/?a=1', '//shop.test/login', 'HTTP://SHOP.TEST/login',
    "{{ url('http://shop.test/login') }}",
]);

it('guesses the root for a relative path on a page no route renders', function () {
    file_put_contents("{$this->root}/resources/views/a.blade.php", '<a href="login">x</a>');
    $edges = array_values(array_filter(Scanner::staticOnly()->scan($this->root)->graph->edges(), fn ($e) => $e->type->value === 'navigates_to'));

    expect($edges)->toHaveCount(1)
        ->and($edges[0]->to)->toBe('route:GET:/login')
        ->and($edges[0]->confidence->value)->toBe('inferred')
        ->and($edges[0]->meta)->toBe(['href' => 'login', 'relative' => true, 'via' => 'assumed-root']);
});

it('treats other hosts as leaving the app', function () {
    file_put_contents("{$this->root}/.env", "APP_URL=http://shop.test\n");

    expect(linkTargets($this->root, ['https://other.test/login', 'http://shop.test.evil.test/login', 'http://shop.test:8000/login']))->toBe([]);
});

it('maps the app URL itself to the root and strips its sub-folder', function () {
    file_put_contents("{$this->root}/.env", "APP_URL=http://localhost/shop/\n");

    expect(linkTargets($this->root, ['http://localhost/shop', 'http://localhost/shop/login']))
        ->toEqualCanonicalizing(['route:GET:/', 'route:GET:/login'])
        ->and(linkTargets($this->root, ['http://localhost/other']))->toBe([]);
});
