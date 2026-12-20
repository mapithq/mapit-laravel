<?php

namespace Mapit\Inertia\Scan;

/**
 * The links, forms and buttons of a `.jsx` / `.tsx` Inertia page (ADR 0026): `<Link>`,
 * v2's `<Form>`, and a `<form onSubmit>` or `<button onClick>` whose handler visits a URL
 * through `router`, a `useForm` form or a verb taken out of `useForm()`. Read from text.
 */
final class ReactReader
{
    /** @return list<ClientElement> */
    public static function read(string $source): array
    {
        return self::analyze($source)->elements;
    }

    public static function analyze(string $source): ClientFile
    {
        $scan = ScriptScanner::scan($source);
        $elements = JsxScanner::elements($source);

        $found = [];
        foreach ($elements as $element) {
            array_push($found, ...self::element($element, $elements, $source, $scan));
        }

        // `Page.layout = AppLayout` and `Page.layout = (page) => <AppLayout>{page}</AppLayout>`.
        $layouts = ScriptScanner::layouts($source);
        if (preg_match_all('/\.layout\s*=\s*([^\n;]*)/', $source, $assigned, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($assigned as $match) {
                $line = substr_count($source, "\n", 0, $match[0][1]) + 1;
                preg_match_all('/<([A-Z][\w]*)/', $match[1][0], $tags);
                foreach ($tags[1] as $tag) {
                    $layouts[] = ['local' => $tag, 'spec' => null, 'line' => $line];
                }
            }
        }

        return new ClientFile(
            $found, $scan['imports'],
            array_map(static fn (array $element): array => ['name' => $element['name'], 'line' => $element['line']], $elements),
            $layouts,
        );
    }

    /**
     * @param  array<string, mixed>  $element
     * @param  list<array<string, mixed>>  $all
     * @param  array{functions: array<string, list<ScriptCall>>, forms: list<string>, bare: list<string>, imports: array<string, array{imported: string, spec: string, line: int}>}  $scan
     * @return list<ClientElement>
     */
    private static function element(array $element, array $all, string $source, array $scan): array
    {
        $name = $element['name'];
        $imports = $scan['imports'];
        $conditions = self::conditions($element, $all, $source);

        if ($name === 'a') {
            $click = $element['attrs']['onClick'] ?? null;
            $expression = ($click[0] ?? null) === 'expr' ? $click[1] : '';
            $calls = [];
            if ($expression !== '') {
                $handler = ScriptScanner::expression($expression, $element['line'], $scan['forms'], $scan['bare'], $imports);
                $calls = $handler['calls'] ?: ($scan['functions'][$handler['handler'] ?? ''] ?? []);
            }

            return VueReader::anchor(self::attribute($element, 'href', $imports), $element['text'], $element['line'], $conditions, $click !== null, VueReader::preventsDefault($expression), $calls);
        }
        if (in_array($name, ['Link', 'InertiaLink'], true)) {
            $href = self::attribute($element, 'href', $imports);
            if ($href === null) {
                return [];
            }
            $explicit = self::attribute($element, 'method', $imports) !== null;
            $method = strtoupper(self::attribute($element, 'method', $imports)[1] ?? 'get');
            $as = self::attribute($element, 'as', $imports)[1] ?? 'a';
            preg_match_all('/[\'"]([^\'"]+)[\'"]/', ($element['attrs']['only'] ?? [1 => ''])[1], $only);

            return VueReader::emit(strtolower((string) $as) === 'button' ? 'button' : 'link', $method, $href, $element['text'], $element['line'], [], $only[1], $conditions, $explicit, rewritten: true);
        }
        if ($name === 'Form') {
            $action = self::attribute($element, 'action', $imports);
            $explicit = self::attribute($element, 'method', $imports) !== null;
            if ($action === null && isset($element['attrs']['...'])) { // Wayfinder: <Form {...store.form()}>
                $action = ScriptScanner::url($element['attrs']['...'][1], $element['line'], $imports);
                $explicit = isset($action[2]) && $action[2] !== 'form';
            }
            if ($action === null) {
                return [];
            }
            $method = strtoupper(self::attribute($element, 'method', $imports)[1] ?? (isset($action[2]) && $action[2] !== 'form' ? $action[2] : ($action[0] === ScriptCall::ACTION ? 'post' : 'get')));

            return VueReader::emit('form', $method, $action, self::formLabel($element, $all), $element['line'], [], [], $conditions, $explicit, rewritten: true);
        }

        $attribute = match ($name) {
            'form' => 'onSubmit',
            'button' => 'onClick',
            default => null,
        };
        $expression = $attribute === null ? null : ($element['attrs'][$attribute] ?? null);
        if ($expression === null || $expression[0] !== 'expr') {
            return [];
        }

        $handler = ScriptScanner::expression($expression[1], $element['line'], $scan['forms'], $scan['bare'], $imports);
        $calls = $handler['calls'];
        if ($calls === [] && $handler['handler'] !== null) {
            $calls = $scan['functions'][$handler['handler']] ?? [];
        }
        $kind = $name === 'form' ? 'form' : 'button';
        $label = $kind === 'form' ? self::formLabel($element, $all) : $element['text'];

        $found = [];
        foreach ($calls as $call) {
            array_push($found, ...VueReader::emit($kind, $call->method, [$call->urlKind, $call->url], $label, $element['line'], [$call->line], $call->only, $conditions, $call->explicit));
        }

        return $found;
    }

    /**
     * A string attribute is a literal; `{expr}` is an expression.
     *
     * @param  array<string, mixed>  $element
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return array{0: string, 1: string, 2?: string}|null `[kind, value]`
     */
    private static function attribute(array $element, string $name, array $imports = []): ?array
    {
        $attribute = $element['attrs'][$name] ?? null;

        return match ($attribute[0] ?? null) {
            'str' => [ScriptCall::LITERAL, trim($attribute[1])],
            'expr' => ScriptScanner::url($attribute[1], $element['line'], $imports),
            default => null,
        };
    }

    /**
     * The `{cond && (` behind the element and each of its ancestors, outermost first.
     *
     * @param  array<string, mixed>  $element
     * @param  list<array<string, mixed>>  $all
     * @return list<array{expr: string, line: int}>
     */
    private static function conditions(array $element, array $all, string $source): array
    {
        $conditions = [];
        for ($current = $element; $current !== null; $current = $current['parent'] === null ? null : $all[$current['parent']]) {
            $found = JsxScanner::condition($current['before']);
            if ($found !== null) {
                $offset = $current['start'] - strlen($current['before']) + $found[1];
                array_unshift($conditions, ['expr' => $found[0], 'line' => substr_count($source, "\n", 0, $offset) + 1]);
            }
        }

        return $conditions;
    }

    /** What a person sees on a form: the text of its first button. */
    private static function formLabel(array $form, array $all): string
    {
        foreach ($all as $element) {
            for ($parent = $element['parent']; $parent !== null; $parent = $all[$parent]['parent']) {
                if ($parent === $form['index'] && $element['name'] === 'button' && $element['text'] !== '') {
                    return $element['text'];
                }
            }
        }

        return '';
    }
}
