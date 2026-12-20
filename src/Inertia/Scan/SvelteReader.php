<?php

namespace Mapit\Inertia\Scan;

/**
 * The links, forms and buttons of a Svelte 4 or 5 Inertia page (ADR 0026): `<Link>`, v2's
 * `<Form>`, `<a use:inertia>`, and a `<form>` or `<button>` whose `on:submit` / `on:click`
 * (Svelte 4) or `onsubmit` / `onclick` (Svelte 5) calls `router`, a `useForm` form (`form.post()`
 * or the store's `$form.post()`) or a function of the script that does. `{#if}` blocks above an
 * element are its conditions. Read from text.
 */
final class SvelteReader
{
    /** @return list<ClientElement> */
    public static function read(string $source): array
    {
        return self::analyze($source)->elements;
    }

    public static function analyze(string $source): ClientFile
    {
        $forms = $bare = $functions = $imports = $layouts = [];
        preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $source, $scripts, PREG_OFFSET_CAPTURE);
        foreach ($scripts[1] as [$code, $offset]) {
            $scan = ScriptScanner::scan($code, substr_count($source, "\n", 0, $offset) + 1);
            $forms = [...$forms, ...$scan['forms']];
            $bare = [...$bare, ...$scan['bare']];
            $imports = [...$imports, ...$scan['imports']];
            $layouts = [...$layouts, ...ScriptScanner::layouts($code, substr_count($source, "\n", 0, $offset) + 1)];
            foreach ($scan['functions'] as $name => $calls) {
                $functions[$name] = [...($functions[$name] ?? []), ...$calls];
            }
        }

        // The markup is everything but the script and style blocks, which keep their lines.
        $markup = preg_replace_callback('#<(script|style)\b[^>]*>.*?</\1>#s', static fn (array $m): string => preg_replace('/[^\n]/', ' ', $m[0]), $source);
        $elements = MarkupScanner::elements($markup);
        $blocks = self::blocks($markup);

        // `export { default as layout } from './AppLayout.svelte'`
        if (preg_match_all('/export\s*\{\s*default\s+as\s+layout\s*\}\s*from\s*[\'"]([^\'"]+)[\'"]/', $source, $exports, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($exports as $match) {
                $layouts[] = ['local' => null, 'spec' => $match[1][0], 'line' => substr_count($source, "\n", 0, $match[0][1]) + 1];
            }
        }

        $found = [];
        foreach ($elements as $element) {
            array_push($found, ...self::element($element, $elements, self::conditions($blocks, $element['start']), $forms, $bare, $functions, $imports));
        }

        return new ClientFile(
            $found, $imports,
            array_map(static fn (array $element): array => ['name' => $element['name'], 'line' => $element['line']], $elements),
            $layouts,
        );
    }

    /**
     * @param  array<string, mixed>  $element
     * @param  list<array<string, mixed>>  $all
     * @param  list<array{expr: string, line: int}>  $conditions
     * @param  list<string>  $forms
     * @param  list<string>  $bare
     * @param  array<string, list<ScriptCall>>  $functions
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return list<ClientElement>
     */
    private static function element(array $element, array $all, array $conditions, array $forms, array $bare, array $functions, array $imports): array
    {
        $name = $element['name'];
        $label = self::text($element['text']);

        if ($name === 'Link') {
            $href = self::attribute($element, 'href', $imports);

            return $href === null ? [] : self::link($element, $href, $label, $conditions, $imports);
        }
        if ($name === 'Form') {
            $action = self::attribute($element, 'action', $imports);
            $explicit = self::attribute($element, 'method', $imports) !== null;
            if ($action === null && isset($element['attrs']['{...}'])) { // Wayfinder: <Form {...store.form()}>
                $action = ScriptScanner::url($element['attrs']['{...}'], $element['line'], $imports);
                $explicit = isset($action[2]) && $action[2] !== 'form';
            }
            if ($action === null) {
                return [];
            }
            $method = strtoupper(self::attribute($element, 'method', $imports)[1] ?? (isset($action[2]) && $action[2] !== 'form' ? $action[2] : ($action[0] === ScriptCall::ACTION ? 'post' : 'get')));

            return VueReader::emit('form', $method, $action, self::formLabel($element, $all), $element['line'], [], [], $conditions, $explicit, rewritten: true);
        }
        if (in_array($name, ['a', 'button'], true) && self::useInertia($element) !== null) {
            $options = self::useInertia($element);
            $attribute = self::attribute($element, 'href', $imports);
            $href = $attribute ?? (isset($options['href']) ? [ScriptCall::LITERAL, $options['href']] : null);

            return $href === null ? [] : VueReader::emit($name === 'button' ? 'button' : 'link', strtoupper($options['method'] ?? 'get'), $href, $label, $element['line'], [], [], $conditions, rewritten: $attribute === null);
        }

        if ($name === 'a') {
            $handled = $cancels = false;
            $calls = [];
            foreach ($element['attrs'] as $key => $value) {
                $modifiers = explode('|', $key);
                if (! in_array(array_shift($modifiers), ['on:click', 'onclick'], true)) {
                    continue;
                }
                $handled = true; // `on:click` with no value hands the event to the parent
                $expression = is_string($value) ? self::unwrap($value) : '';
                $cancels = $cancels || in_array('preventDefault', $modifiers, true) || VueReader::preventsDefault($expression);
                if ($expression !== '') {
                    $handler = ScriptScanner::expression($expression, $element['line'], $forms, $bare, $imports);
                    array_push($calls, ...($handler['calls'] ?: ($functions[$handler['handler'] ?? ''] ?? [])));
                }
            }

            return VueReader::anchor(self::attribute($element, 'href', $imports), $label, $element['line'], $conditions, $handled, $cancels, $calls);
        }

        $events = match ($name) {
            'form' => ['on:submit', 'onsubmit'],
            'button' => ['on:click', 'onclick'],
            default => [],
        };
        $expression = null;
        foreach ($element['attrs'] as $key => $value) {
            if (is_string($value) && in_array(explode('|', $key)[0], $events, true)) {
                $expression = self::unwrap($value);
            }
        }
        if ($expression === null) {
            return [];
        }

        $handler = ScriptScanner::expression($expression, $element['line'], $forms, $bare, $imports);
        $calls = $handler['calls'];
        if ($calls === [] && $handler['handler'] !== null) {
            $calls = $functions[$handler['handler']] ?? [];
        }
        $kind = $name === 'form' ? 'form' : 'button';
        $label = $kind === 'form' ? self::formLabel($element, $all) : $label;

        $found = [];
        foreach ($calls as $call) {
            array_push($found, ...VueReader::emit($kind, $call->method, [$call->urlKind, $call->url], $label, $element['line'], [$call->line], $call->only, $conditions, $call->explicit));
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $element
     * @param  array{0: string, 1: string}  $href
     * @param  list<array{expr: string, line: int}>  $conditions
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return list<ClientElement>
     */
    private static function link(array $element, array $href, string $label, array $conditions, array $imports): array
    {
        $explicit = self::attribute($element, 'method', $imports) !== null;
        $method = strtoupper(self::attribute($element, 'method', $imports)[1] ?? 'get');
        $as = self::attribute($element, 'as', $imports)[1] ?? 'a';
        $only = [];
        if (is_string($element['attrs']['only'] ?? null)) {
            preg_match_all('/[\'"]([^\'"]+)[\'"]/', $element['attrs']['only'], $keys);
            $only = $keys[1];
        }

        return VueReader::emit(strtolower((string) $as) === 'button' ? 'button' : 'link', $method, $href, $label, $element['line'], [], $only, $conditions, $explicit, rewritten: true);
    }

    /**
     * `href="/x"` is a literal, `href="/x/{id}"` a pattern and `href={expr}` an expression.
     *
     * @param  array<string, mixed>  $element
     * @param  array<string, array{imported: string, spec: string, line: int}>  $imports
     * @return array{0: string, 1: string, 2?: string}|null `[kind, value]`
     */
    private static function attribute(array $element, string $name, array $imports = []): ?array
    {
        $value = $element['attrs'][$name] ?? null;
        if (! is_string($value)) {
            return null;
        }
        if (self::isMustache($value)) {
            return ScriptScanner::url(substr($value, 1, -1), $element['line'], $imports);
        }
        if (str_contains($value, '{')) {
            return [ScriptCall::PATTERN, preg_replace('/\{[^}]*\}/', '{}', trim($value))];
        }

        return [ScriptCall::LITERAL, trim($value)];
    }

    /**
     * The options of `use:inertia` / `use:inertia={{ href: '/x', method: 'post' }}`, or null when
     * the element does not use the action.
     *
     * @param  array<string, mixed>  $element
     * @return array{href?: string, method?: string}|null
     */
    private static function useInertia(array $element): ?array
    {
        foreach ($element['attrs'] as $key => $value) {
            if ($key !== 'use:inertia') {
                continue;
            }
            $options = [];
            if (is_string($value)) {
                foreach (['href', 'method'] as $option) {
                    if (preg_match('/\b'.$option.'\s*:\s*[\'"]([^\'"]+)[\'"]/', $value, $m)) {
                        $options[$option] = $m[1];
                    }
                }
            }

            return $options;
        }

        return null;
    }

    private static function isMustache(string $value): bool
    {
        return str_starts_with($value, '{') && JsxScanner::closing($value, 0) === strlen($value) - 1;
    }

    private static function unwrap(string $value): string
    {
        return self::isMustache($value) ? trim(substr($value, 1, -1)) : $value;
    }

    /**
     * Where each `{#if}` block opens, branches and closes.
     *
     * @return list<array{0: int, 1: string, 2: string, 3: int}> offset, tag, expression, line
     */
    private static function blocks(string $markup): array
    {
        preg_match_all('/\{\s*(#if|:else if|:else|\/if)\b\s*([^}]*)\}/', $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $m): array => [
            $m[0][1], $m[1][0], trim(preg_replace('/\s+/', ' ', $m[2][0])), substr_count($markup, "\n", 0, $m[0][1]) + 1,
        ], $matches);
    }

    /**
     * The conditions open at `$offset`, outermost first. `{:else if x}` replaces the branch's
     * condition with `x` and `{:else}` negates it; earlier branches are not negated.
     *
     * @param  list<array{0: int, 1: string, 2: string, 3: int}>  $blocks
     * @return list<array{expr: string, line: int}>
     */
    private static function conditions(array $blocks, int $offset): array
    {
        $stack = [];
        foreach ($blocks as [$at, $tag, $expr, $line]) {
            if ($at >= $offset) {
                break;
            }
            match ($tag) {
                '#if' => $stack[] = ['expr' => $expr, 'line' => $line],
                ':else if' => $stack === [] ?: $stack[count($stack) - 1] = ['expr' => $expr, 'line' => $line],
                ':else' => $stack === [] ?: $stack[count($stack) - 1] = ['expr' => '!('.$stack[count($stack) - 1]['expr'].')', 'line' => $line],
                default => array_pop($stack),
            };
        }

        return $stack;
    }

    /** What a person sees on a form: the text of its first button. */
    private static function formLabel(array $form, array $all): string
    {
        foreach ($all as $element) {
            for ($parent = $element['parent']; $parent !== null; $parent = $all[$parent]['parent']) {
                if ($parent === $form['index'] && $element['name'] === 'button' && self::text($element['text']) !== '') {
                    return self::text($element['text']);
                }
            }
        }

        return '';
    }

    /** Text with block tags gone and `{expr}` shown as `expr`. */
    private static function text(string $text): string
    {
        $text = preg_replace('/\{\s*[#:\/@][^}]*\}/', ' ', $text);
        $text = preg_replace('/\{\s*([^{}]*?)\s*\}/', '$1', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
