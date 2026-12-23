<?php

use Mapit\Routes\ConditionIdentity;
use Mapit\Support\PhpParserFactory;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** The identity of the condition of the `if` in `$code` (invented names; `App\Routing` is the namespace). */
function identityOf(string $condition, string $namespace = 'App\Routing', string $uses = 'use App\Shop\Feature;'): ?array
{
    $header = $namespace === '' ? '' : "namespace {$namespace};";
    $parsed = PhpParserFactory::parse("<?php {$header} {$uses} if ({$condition}) {}");
    $if = (new NodeFinder)->findFirstInstanceOf($parsed->stmts, Stmt\If_::class);

    return ConditionIdentity::of($if->cond, 'app/Routing.php');
}

it('gives a call that answers the same each time a key, and the opposite of it the other sign', function (string $condition, string $key, bool $neg, string $namespace = 'App\Routing') {
    expect(identityOf($condition, $namespace))->toBe(['key' => $key, 'neg' => $neg]);
})->with([
    'function' => ['shop_enabled()', 'App\Routing\shop_enabled()', false],
    'negated function' => ['! shop_enabled()', 'App\Routing\shop_enabled()', true],
    'negated twice' => ['!! shop_enabled()', 'App\Routing\shop_enabled()', false],
    'negated in parentheses' => ['!(shop_enabled())', 'App\Routing\shop_enabled()', true],
    'global function' => ['\shop_enabled()', 'shop_enabled()', false],
    'static call' => ['Feature::on()', 'App\Shop\Feature::on()', false],
    'this method' => ['$this->shopOn()', '$this->shopOn() @app/Routing.php', false],
    'config' => ["config('shop.beta')", 'config("shop.beta")', false],
    'config in double quotes' => ['config("shop.beta")', 'config("shop.beta")', false],
    'negated config' => ["! config('shop.beta')", 'config("shop.beta")', true],
    'env' => ["env('SHOP_BETA', false)", 'env("SHOP_BETA",false)', false],
    'environment' => ["app()->environment('local')", 'app()->environment("local")', false],
    'strict equal' => ["config('shop.mode') === 'live'", 'config("shop.mode") === "live"', false],
    'strict not equal' => ["config('shop.mode') !== 'live'", 'config("shop.mode") === "live"', true],
    'loose not equal' => ["config('shop.mode') != 'live'", 'config("shop.mode") == "live"', true],
    'literal first' => ["'live' === config('shop.mode')", 'config("shop.mode") === "live"', false],
    'negated comparison' => ["! (config('shop.mode') !== 'live')", 'config("shop.mode") === "live"', false],
    'config in a file with no namespace' => ["config('shop.beta')", 'config("shop.beta")', false, ''],
    'compared to a boolean' => ['Feature::on() === true', 'App\Shop\Feature::on() === true', false],
]);

it('keeps a name by what it resolves to, not by how it is written', function () {
    // The same written name in two namespaces, or imported from two places, is not the same call.
    expect(identityOf('shop_enabled()', 'App\A')['key'])->not->toBe(identityOf('shop_enabled()', 'App\B')['key'])
        ->and(identityOf('Feature::on()', 'App\A', 'use App\One\Feature;')['key'])->not->toBe(identityOf('Feature::on()', 'App\A', 'use App\Two\Feature;')['key'])
        ->and(identityOf('Feature::on()', 'App\A', 'use App\One\Feature;')['key'])->toBe(identityOf('\App\One\Feature::on()', 'App\B', '')['key'])
        ->and(identityOf('config("a")')['key'])->toBe(identityOf("config('a')")['key'])
        // The framework's helpers are the global ones in any namespace.
        ->and(identityOf("config('a')", 'App\A')['key'])->toBe(identityOf("config('a')", 'App\B')['key'])
        // The key is the whole condition, never a shortened text.
        ->and(identityOf("config('".str_repeat('a', 300)."1')")['key'])->not->toBe(identityOf("config('".str_repeat('a', 300)."2')")['key']);
});

it('gives no identity to a condition that may answer differently each time or that Mapit cannot name', function (string $condition) {
    expect(identityOf($condition))->toBeNull();
})->with([
    'variable' => ['$enabled'],
    'variable call' => ['$shop->enabled()'],
    'property' => ['$this->enabled'],
    'array read' => ["\$_SERVER['SHOP']"],
    'call on a call' => ['request()->getHost() === "x.test"'],
    'call on a call without literal' => ["session()->pull('x')"],
    'call with a non-literal argument' => ['config($key)'],
    'config with no argument' => ['config()'],
    'function with an argument' => ["shop_enabled('a')"],
    'now' => ['now()'],
    'time' => ['time() > 5'],
    'random_int' => ['random_int(1, 2)'],
    'random without argument' => ['mt_rand()'],
    'static random' => ['Feature::random()'],
    'carbon now' => ['\Carbon\Carbon::now()'],
    'string random' => ['\Illuminate\Support\Str::random()'],
    'self call' => ['self::on()'],
    'two conditions' => ['shop_enabled() && other()'],
    'or' => ['shop_enabled() || other()'],
    'isset' => ["isset(\$a['b'])"],
    'empty' => ['empty($a)'],
    'closure' => ['(function () { return true; })()'],
    'comparison with a call' => ["config('a') === config('b')"],
    'comparison with a variable' => ["config('a') === \$mode"],
    'literal' => ['true'],
]);

it('never mixes loose and strict comparison', function () {
    expect(identityOf("config('a') == 'x'")['key'])->not->toBe(identityOf("config('a') === 'x'")['key']);
});
