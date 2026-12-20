<?php

namespace Mapit\Inertia\Scan;

/**
 * The links, forms and buttons of a Vue single-file component that Inertia follows (ADR 0026),
 * for Vue 3 and the Vue 2 spellings: `<Link>` / `<inertia-link>`, v2's `<Form>`, a `<form>`
 * or `<button>` whose handler calls `router` / `$inertia` / a `useForm` form, inline or in a
 * function of the script. Read from text, no Node needed.
 */
final class VueReader
{
    private const LINKS = ['link', 'inertia-link', 'inertialink'];

    /** @return list<ClientElement> */
    public static function read(string $source): array
    {
        return self::analyze($source)->elements;
    }

    public static function analyze(string $source): ClientFile
    {
        $forms = [];
        $functions = [];
        $imports = [];
        $layouts = [];
        preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $source, $scripts, PREG_OFFSET_CAPTURE);
        foreach ($scripts[1] as [$code, $offset]) {
            $scan = ScriptScanner::scan($code, self::lineAt($source, $offset));
            $imports = [...$imports, ...$scan['imports']];
            $layouts = [...$layouts, ...ScriptScanner::layouts($code, self::lineAt($source, $offset))];
            $forms = [...$forms, ...$scan['forms']];
            foreach ($scan['functions'] as $name => $calls) {
                $functions[$name] = [...($functions[$name] ?? []), ...$calls];
            }
        }

        if (! preg_match('#^<template\b[^>]*>#m', $source, $open, PREG_OFFSET_CAPTURE)) {
            return new ClientFile([], $imports, [], $layouts);
        }
        $start = $open[0][1] + strlen($open[0][0]);
        $end = strrpos($source, '</template>');
        $html = substr($source, $start, ($end === false || $end < $start ? strlen($source) : $end) - $start);
        $elements = MarkupScanner::elements($html, self::lineAt($source, $start));

        $found = [];
        foreach ($elements as $element) {
            array_push($found, ...self::element($element, $elements, $forms, $functions, $imports));
        }

        return new ClientFile(
            $found, $imports,
            array_map(static fn (array $element): array => ['name' => $element['name'], 'line' => $element['line']], $elements),
            $layouts,
        );
    }

    /**
     * @param  array{name: string, attrs: array<string, string|true>, line: int, parent: int|null, text: string, index: int}  $element
     * @param  list<array{name: string, attrs: array<string, string|true>, line: int, parent: int|null, text: string, index: int}>  $all
     * @param  list<string>  $forms
     * @param  array<string, list<ScriptCall>>  $functions
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return list<ClientElement>
     */
    private static function element(array $element, array $all, array $forms, array $functions, array $imports): array
    {
        $name = strtolower($element['name']);
        $conditions = self::conditions($element, $all);

        if ($element['name'] === 'a') {
            return self::anchor(self::attribute($element, 'href', $imports), self::text($element['text']), $element['line'], $conditions, ...self::click($element, $forms, $functions, $imports));
        }
        if (in_array($name, self::LINKS, true)) {
            return self::link($element, $conditions, $imports);
        }
        if ($name === 'form' && $element['name'] === 'Form') {
            $name = 'inertiaform';
        }
        if ($name === 'inertiaform') {
            $action = self::attribute($element, 'action', $imports);
            $explicit = self::attribute($element, 'method', $imports) !== null;
            if ($action === null && is_string($element['attrs']['v-bind'] ?? null)) { // Wayfinder: <Form v-bind="store.form()">
                $action = ScriptScanner::url($element['attrs']['v-bind'], $element['line'], $imports);
                $explicit = isset($action[2]) && $action[2] !== 'form';
            }
            if ($action === null) {
                return [];
            }
            $method = strtoupper(self::attribute($element, 'method', $imports)[1] ?? (isset($action[2]) && $action[2] !== 'form' ? $action[2] : ($action[0] === ScriptCall::ACTION ? 'post' : 'get')));

            return self::emit('form', $method, $action, self::formLabel($element, $all), $element['line'], [], [], $conditions, $explicit, rewritten: true);
        }

        $handlerName = match ($name) {
            'form' => 'submit',
            'button' => 'click',
            default => null,
        };
        if ($handlerName === null) {
            return [];
        }
        $expression = self::handler($element, $handlerName);
        if ($expression === null) {
            return [];
        }

        $scan = ScriptScanner::expression($expression, $element['line'], $forms, [], $imports);
        $calls = $scan['calls'];
        $extra = [];
        if ($calls === [] && $scan['handler'] !== null) {
            $calls = $functions[$scan['handler']] ?? [];
            $extra = array_map(static fn (ScriptCall $call): int => $call->line, $calls);
        }
        $kind = $name === 'form' ? 'form' : 'button';
        $label = $kind === 'form' ? self::formLabel($element, $all) : self::text($element['text']);

        $found = [];
        foreach ($calls as $call) {
            array_push($found, ...self::emit($kind, $call->method, [$call->urlKind, $call->url], $label, $element['line'], [$call->line], $call->only, $conditions, $call->explicit));
        }

        return $found;
    }

    /**
     * @param  array{name: string, attrs: array<string, string|true>, line: int, parent: int|null, text: string, index: int}  $element
     * @param  list<array{expr: string, line: int}>  $conditions
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return list<ClientElement>
     */
    private static function link(array $element, array $conditions, array $imports): array
    {
        $href = self::attribute($element, 'href', $imports);
        if ($href === null) {
            return [];
        }
        $explicit = self::attribute($element, 'method', $imports) !== null;
        $method = strtoupper(self::attribute($element, 'method', $imports)[1] ?? 'get');
        $as = self::attribute($element, 'as', $imports)[1] ?? 'a';
        $only = [];
        $onlyAttr = self::attribute($element, 'only', $imports);
        if ($onlyAttr !== null && $onlyAttr[0] === ScriptCall::DYNAMIC) {
            preg_match_all('/[\'"]([^\'"]+)[\'"]/', $onlyAttr[1], $keys);
            $only = $keys[1];
        }

        return self::emit(strtolower((string) $as) === 'button' ? 'button' : 'link', $method, $href, self::text($element['text']), $element['line'], [], $only, $conditions, $explicit, rewritten: true);
    }

    /**
     * What an `<a>` is (ADR 0027, amendment). Visits in its click handler replace the `href`; a click that is
     * cancelled and visits nothing follows nothing; after any other handler the `href` may or may not be followed.
     *
     * @param  array{0: string, 1: string}|null  $href
     * @param  list<array{expr: string, line: int}>  $conditions
     * @param  bool  $handled  whether it has a click handler
     * @param  bool  $cancels  whether that handler cancels the click
     * @param  list<ScriptCall>  $calls  the visits of that handler
     * @return list<ClientElement>
     */
    public static function anchor(?array $href, string $label, int $line, array $conditions, bool $handled = false, bool $cancels = false, array $calls = []): array
    {
        $found = [];
        foreach ($calls as $call) {
            array_push($found, ...self::emit('link', $call->method, [$call->urlKind, $call->url], $label, $line, [$call->line], $call->only, $conditions, $call->explicit, anchor: 'call'));
        }
        if ($calls !== [] || $cancels || $href === null || (in_array($href[0], [ScriptCall::LITERAL, ScriptCall::PATTERN], true) && $href[1] === '')) {
            return $found;
        }

        return self::emit('link', 'GET', $href, $label, $line, [], [], $conditions, anchor: 'href', unfollowed: $handled);
    }

    /**
     * The click of an `<a>`: `@click`, `@click.prevent`. A handler for another button or a key held down does not
     * say what a plain click does.
     *
     * @param  array{name: string, attrs: array<string, string|true>, line: int, parent: int|null, text: string, index: int}  $element
     * @param  list<string>  $forms
     * @param  array<string, list<ScriptCall>>  $functions
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return array{handled: bool, cancels: bool, calls: list<ScriptCall>}
     */
    private static function click(array $element, array $forms, array $functions, array $imports): array
    {
        $handled = $cancels = false;
        $calls = [];
        foreach ($element['attrs'] as $key => $value) {
            if (! preg_match('/^(?:@|v-on:)click((?:\.[\w-]+)*)$/', $key, $m)) {
                continue;
            }
            $modifiers = explode('.', ltrim($m[1], '.'));
            if (array_intersect($modifiers, ['middle', 'right', 'ctrl', 'meta', 'shift', 'alt']) !== []) {
                continue;
            }
            $prevents = in_array('prevent', $modifiers, true);
            $expression = is_string($value) ? trim($value) : '';
            if ($expression === '' && ! $prevents) {
                continue; // `@click.stop` alone cannot cancel the link
            }
            $handled = true;
            $cancels = $cancels || $prevents || self::preventsDefault($expression);
            if ($expression !== '') {
                $scan = ScriptScanner::expression($expression, $element['line'], $forms, [], $imports);
                array_push($calls, ...($scan['calls'] ?: ($functions[$scan['handler'] ?? ''] ?? [])));
            }
        }

        return ['handled' => $handled, 'cancels' => $cancels, 'calls' => $calls];
    }

    /** Only the handler's own expression is looked at: a `preventDefault` inside a named function is not seen. */
    public static function preventsDefault(string $expression): bool
    {
        return preg_match('/\bpreventDefault\s*\(/', $expression) === 1;
    }

    /**
     * @param  array{0: string, 1: string}  $target  `[kind, url]`
     * @param  list<int>  $lines
     * @param  list<string>  $only
     * @param  list<array{expr: string, line: int}>  $conditions
     * @param  bool  $explicit  whether the code says the method; only a Wayfinder action cares, as the route has its own
     * @param  bool  $rewritten  see {@see ClientElement}
     * @return list<ClientElement>
     */
    public static function emit(string $kind, string $method, array $target, string $label, int $line, array $lines, array $only, array $conditions, bool $explicit = true, bool $rewritten = false, ?string $anchor = null, bool $unfollowed = false): array
    {
        [$targetKind, $url] = $target;
        if (in_array($targetKind, [ScriptCall::LITERAL, ScriptCall::PATTERN], true) && preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#)~i', $url)) {
            return []; // another site, a mail link or an anchor
        }
        $url = match ($targetKind) {
            ScriptCall::DYNAMIC => '{'.$url.'}',
            ScriptCall::ROUTE => "route:{$url}",
            ScriptCall::ACTION => "action:{$url}",
            default => $url,
        };

        return [new ClientElement($kind, $method, $targetKind, $url, $label === '' ? "{$kind} {$url}" : $label, $line, $lines, $only, $conditions, $targetKind === ScriptCall::ACTION && ! $explicit, $rewritten, $anchor, $unfollowed)];
    }

    /**
     * A static attribute is a literal; `:name="expr"` is an expression.
     *
     * @param  array{name: string, attrs: array<string, string|true>, line: int, parent: int|null, text: string, index: int}  $element
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return array{0: string, 1: string, 2?: string}|null `[kind, value]`, `kind` being what ScriptScanner::url says
     */
    private static function attribute(array $element, string $name, array $imports = []): ?array
    {
        foreach ($element['attrs'] as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            if ($key === $name) {
                return [ScriptCall::LITERAL, trim($value)];
            }
            if ($key === ":{$name}" || $key === "v-bind:{$name}") {
                return ScriptScanner::url($value, $element['line'], $imports);
            }
        }

        return null;
    }

    /** The expression of `@click` / `@click.prevent` / `v-on:click`. */
    private static function handler(array $element, string $event): ?string
    {
        foreach ($element['attrs'] as $key => $value) {
            if (is_string($value) && preg_match('/^(?:@|v-on:)'.$event.'(?:\.[\w.]+)?$/', $key)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The `v-if` / `v-else-if` / `v-show` of the element and its ancestors, outermost first.
     *
     * @param  list<array{name: string, attrs: array<string, string|true>, line: int, parent: int|null, text: string, index: int}>  $all
     * @return list<array{expr: string, line: int}>
     */
    private static function conditions(array $element, array $all): array
    {
        $conditions = [];
        for ($current = $element; $current !== null; $current = $current['parent'] === null ? null : $all[$current['parent']]) {
            foreach (['v-if', 'v-else-if', 'v-show'] as $directive) {
                if (is_string($current['attrs'][$directive] ?? null)) {
                    array_unshift($conditions, ['expr' => trim(preg_replace('/\s+/', ' ', $current['attrs'][$directive])), 'line' => $current['line']]);
                }
            }
        }

        return $conditions;
    }

    /** What a person sees on a form: the text of its submit button. */
    private static function formLabel(array $form, array $all): string
    {
        foreach ($all as $element) {
            for ($parent = $element['parent']; $parent !== null; $parent = $all[$parent]['parent']) {
                if ($parent === $form['index'] && strtolower($element['name']) === 'button') {
                    $label = self::text($element['text']);
                    if ($label !== '') {
                        return $label;
                    }
                }
            }
        }

        return '';
    }

    /** Text with its tags gone and `{{ expr }}` shown as `expr`. */
    private static function text(string $text): string
    {
        $text = preg_replace('/\{\{\s*(.*?)\s*\}\}/s', '$1', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    private static function lineAt(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, $offset) + 1;
    }
}
