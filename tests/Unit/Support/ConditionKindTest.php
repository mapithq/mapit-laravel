<?php

use Mapit\Support\ConditionKind;
use Mapit\Support\PhpParserFactory;
use PhpParser\Node\Stmt;

function kindOf(string $code, ?callable $helper = null): string
{
    $stmt = PhpParserFactory::parse("<?php {$code};")->stmts[0];
    assert($stmt instanceof Stmt\Expression);

    return ConditionKind::of($stmt->expr, $helper);
}

it('classifies a condition by what it asks about, never by a value', function (string $code, string $kind) {
    expect(kindOf($code))->toBe($kind);
})->with([
    ["\$_SERVER['HTTP_HOST'] === 'panel.shop.test'", 'request_host'],
    ['request()->getHost() === config(\'shop.panel_host\')', 'request_host'],
    ['Request::getHost() === \'x\'', 'request_host'],
    ['$request->getHost() === \'x\'', 'request_host'],
    ['url()->current() === \'x\'', 'request_host'],
    ['app(\'request\')->isSecure()', 'request_host'],
    ['$this->app[\'request\']->getHost() === \'x\'', 'request_host'],
    ['app()[\'request\']->isSecure()', 'request_host'],
    ['getenv(\'SHOP_BETA\')', 'env_config'],
    ['$_ENV[\'SHOP_BETA\'] === \'1\'', 'env_config'],
    ['Env::get(\'SHOP_BETA\')', 'env_config'],
    ['app()->runningInConsole()', 'console'],
    ['! app()->runningInConsole()', 'console'],
    ['app()->runningUnitTests()', 'console'],
    ['PHP_SAPI === \'cli\'', 'console'],
    ['php_sapi_name() === \'cli\'', 'console'],
    ['config(\'shop.beta\')', 'env_config'],
    ['env(\'SHOP_BETA\', false)', 'env_config'],
    ['app()->environment(\'local\')', 'env_config'],
    ['app()->isLocal()', 'env_config'],
    ['app()->isProduction()', 'env_config'],
    ['true', 'other'],
    ['$this->betaEnabled()', 'other'],
    ['shop_feature(\'beta\')', 'other'],
]);

it('takes the first kind of the table for a mixed condition', function () {
    expect(kindOf('config(\'shop.beta\') && request()->getHost() === \'x\''))->toBe('request_host')
        ->and(kindOf('config(\'shop.beta\') && app()->runningInConsole()'))->toBe('console')
        ->and(kindOf('shop_feature(\'beta\') && config(\'shop.beta\')'))->toBe('env_config');
});

it('follows a helper one level when its body is one return, and calls a longer helper other', function () {
    $helpers = [
        'is_panel_host' => PhpParserFactory::parse('<?php return $_SERVER[\'HTTP_HOST\'] === env(\'PANEL_HOST\');')->stmts[0]->expr,
        'wraps_helper' => PhpParserFactory::parse('<?php return is_panel_host();')->stmts[0]->expr,
    ];
    $lookup = static fn (string $name) => $helpers[$name] ?? null; // a longer body is not given to the classifier

    expect(kindOf('is_panel_host()', $lookup))->toBe('request_host')
        ->and(kindOf('! is_panel_host()', $lookup))->toBe('request_host')
        ->and(kindOf('long_helper()', $lookup))->toBe('other')
        ->and(kindOf('wraps_helper()', $lookup))->toBe('other')
        ->and(kindOf('is_panel_host()'))->toBe('other');
});

it('picks the strongest of several kinds', function () {
    expect(ConditionKind::strongest('other', 'env_config'))->toBe('env_config')
        ->and(ConditionKind::strongest('console', 'request_host', 'other'))->toBe('request_host')
        ->and(ConditionKind::strongest('other'))->toBe('other');
});
