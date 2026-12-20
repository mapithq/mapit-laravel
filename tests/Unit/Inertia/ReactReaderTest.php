<?php

use Mapit\Inertia\Scan\ReactReader;

function reactElements(string $source): array
{
    return array_map(fn ($e) => "{$e->kind} {$e->method} {$e->targetKind} {$e->target} | {$e->label} | L{$e->line}", ReactReader::read($source));
}

it('reads a plain .jsx page with a fragment, an apostrophe in the text and a typed generic', function () {
    $source = <<<'JSX'
    import { Link, router } from '@inertiajs/react'

    export default function Page() {
        const [rows, setRows] = useState<Array<string>>([])
        return (
            <>
                <p>Don't click: it's a trap.</p>
                <Link href="/orders">Orders</Link>
                <button onClick={() => router.post('/orders')}>Order</button>
            </>
        )
    }
    JSX;

    expect(reactElements($source))->toBe([
        'link GET literal /orders | Orders | L8',
        'button POST literal /orders | Order | L9',
    ]);
});

it('takes a condition from `&&` and from a ternary, also on an ancestor', function () {
    $source = <<<'JSX'
    export default function Page({ user }) {
        return (
            <div>
                {user.admin && (
                    <section>
                        <Link href="/admin">Admin</Link>
                    </section>
                )}
                {user.vip ? <Link href="/vip">VIP</Link> : null}
            </div>
        )
    }
    JSX;

    $elements = ReactReader::read($source);

    expect(array_map(fn ($e) => array_column($e->conditions, 'expr'), $elements))->toBe([['user.admin'], ['user.vip']])
        ->and($elements[0]->conditions[0]['line'])->toBe(4);
});

it('reads verbs taken out of useForm and a handler written inline', function () {
    $source = <<<'JSX'
    export default function Page() {
        const { post, put: update } = useForm({})
        return (
            <form onSubmit={(e) => { e.preventDefault(); post('/orders') }}>
                <button>Save</button>
            </form>
        )
    }
    JSX;

    expect(reactElements($source))->toBe(['form POST literal /orders | Save | L4']);
});

it('skips an element whose props are spread and one with an absolute link', function () {
    $source = <<<'JSX'
    export default function Page(props) {
        return (
            <div>
                <Link {...props}>Spread</Link>
                <Link href="https://example.com">Out</Link>
                <Link href={`/orders/${props.id}`}>One</Link>
            </div>
        )
    }
    JSX;

    expect(reactElements($source))->toBe(['link GET pattern /orders/{} | One | L6']);
});

it('reads the href of a plain anchor', function (string $markup, array $elements) {
    $source = "export default function Page({ item }) {\n    return {$markup}\n}\n";
    expect(array_map(fn ($e) => "{$e->method} {$e->targetKind} {$e->target} {$e->anchor}", ReactReader::read($source)))->toBe($elements);
})->with([
    'literal' => ['<a href="/orders">O</a>', ['GET literal /orders href']],
    'template' => ['<a href={`/orders/${item.id}`}>O</a>', ['GET pattern /orders/{} href']],
    'dynamic' => ['<a href={item.url}>O</a>', ['GET dynamic {item.url} href']],
    'external' => ['<a href="https://example.com">O</a>', []],
    'fragment' => ['<a href="#">O</a>', []],
    'empty' => ['<a href="">O</a>', []],
]);

it('decides by the click handler what an anchor does', function (string $markup, array $elements) {
    $source = "import { router } from '@inertiajs/react'\nfunction remove() { router.delete('/orders/1') }\n\nexport default function Page() {\n    return {$markup}\n}\n";
    expect(array_map(fn ($e) => "{$e->method} {$e->target} {$e->anchor}".($e->unfollowed ? ' unfollowed' : ''), ReactReader::read($source)))->toBe($elements);
})->with([
    'a visit replaces the href' => ['<a href="#" onClick={remove}>D</a>', ['DELETE /orders/1 call']],
    'an inline visit' => ["<a href=\"/x\" onClick={(e) => { e.preventDefault(); router.post('/orders') }}>D</a>", ['POST /orders call']],
    'cancelled' => ['<a href="/orders" onClick={(e) => e.preventDefault()}>O</a>', []],
    'a handler that may not cancel' => ['<a href="/orders" onClick={onSelect}>O</a>', ['GET /orders href unfollowed']],
]);
