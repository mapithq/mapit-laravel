<?php

namespace Mapit\Blade;

use PhpParser\Node\Expr;
use PhpParser\PrettyPrinter\Standard;

/**
 * Walks one view's tokens, keeping track of the open form, guard blocks and
 * sections, and collects its elements and the views it pulls in.
 */
final class ViewScanner
{
    private const NEUTRAL_OPEN = ['if', 'unless', 'isset', 'env', 'production', 'hassection', 'sectionmissing', 'error', 'feature'];

    private const NEUTRAL_CLOSE = ['endif', 'endunless', 'endisset', 'endempty', 'endenv', 'endproduction', 'enderror', 'endfeature'];

    /** @var list<ViewElement> */
    public array $elements = [];

    /**
     * `passes` is null unless the include is a component: the slot names and literal data keys it is given.
     * A Livewire embed has the component name in `view`; a `dynamic` one, what was written instead of a name.
     *
     * @var list<array{view: string, directive: string, line: int, guards: list<array<string, mixed>>, optional: bool, inferred: bool, in_loop: bool, class: ?string, passes: ?list<string>, dynamic: bool}>
     */
    public array $includes = [];

    /** @var list<string> */
    public array $sections = [];

    /** @var list<string> */
    public array $livewire = [];

    public ?string $layout = null;

    /** @var list<Token> */
    private array $tokens = [];

    /** @var list<array<string, mixed>|null> one frame per open block; null is a block that guards nothing */
    private array $blocks = [];

    /** @var list<string> */
    private array $openSections = [];

    /** @var list<bool> one per open loop; false in the `@empty` branch of a `@forelse` */
    private array $loops = [];

    /** @var list<list<int>> per open `@component`, its entries in `$includes`: several for `@componentFirst`, none for a computed name */
    private array $openComponents = [];

    /** @var array<string, mixed>|null the open `<form>` */
    private ?array $form = null;

    /** @var list<array<string, mixed>> closed forms, turned into elements once every `form=` button is known */
    private array $forms = [];

    /** @var list<array<string, mixed>> submitters outside any form that name theirs with `form=` */
    private array $detached = [];

    /** @var array{string, int}|null the open link that goes somewhere: its tag, and how deep that tag is nested in it */
    private ?array $link = null;

    /** @var array{string, int}|null the same for an open component that is a form (`<x-form>`, `wire:submit`) */
    private ?array $componentForm = null;

    /** Whether a helper such as `Form::open()` opens a form that has no `<form>` tag here. */
    private readonly bool $helperForm;

    public function __construct(
        public readonly BladeSource $source,
        private readonly TargetParser $targets = new TargetParser,
        private readonly LabelResolver $labels = new LabelResolver,
    ) {
        $this->helperForm = preg_match('/\b(?:Form::(?:open|model)|html\(\)\s*->\s*(?:form|modelForm))\s*\(/', $source->code) === 1;
        $this->tokens = (new BladeTokenizer)->tokenize($source->code);
        foreach ($this->tokens as $index => $token) {
            match ($token->type) {
                Token::DIRECTIVE => $this->directive($token),
                Token::OPEN => $this->open($token, $index),
                Token::CLOSE => $this->close($token),
            };
        }
        $this->closeForm(strlen($source->code));
        $this->formElements();
        usort($this->elements, static fn (ViewElement $a, ViewElement $b): int => $a->offset <=> $b->offset);
    }

    private function close(Token $token): void
    {
        if ($token->name === 'form') {
            $this->closeForm($token->offset);
        }
        $this->link = $this->leave($this->link, $token->name);
        $this->componentForm = $this->leave($this->componentForm, $token->name);
    }

    /**
     * @param  array{string, int}|null  $open
     * @return array{string, int}|null the open element after `$tag` opens: a new one when `$starts`
     */
    private function enter(?array $open, Token $token, bool $starts): ?array
    {
        if ($token->selfClosing) {
            return $open;
        }
        if ($open === null) {
            return $starts ? [$token->name, 1] : null;
        }

        return $open[0] === $token->name ? [$open[0], $open[1] + 1] : $open;
    }

    /**
     * @param  array{string, int}|null  $open
     * @return array{string, int}|null
     */
    private function leave(?array $open, string $tag): ?array
    {
        if ($open === null || strcasecmp($open[0], $tag) !== 0) {
            return $open;
        }

        return $open[1] > 1 ? [$open[0], $open[1] - 1] : null;
    }

    private function directive(Token $token): void
    {
        $name = strtolower($token->name);
        $args = Expressions::arguments($token->arguments);

        $role = RoleDirectives::parse($name);
        if ($role !== null) {
            $this->role($token, $args, ...$role);

            return;
        }

        match (true) {
            in_array($name, ['can', 'cannot', 'canany'], true) => $this->blocks[] = $this->ability($token, $name, $args),
            in_array($name, ['elsecan', 'elsecannot', 'elsecanany'], true) => $this->replaceBlock($this->ability($token, substr($name, 4), $args)),
            in_array($name, ['auth', 'guest'], true) => $this->blocks[] = $this->authentication($token, $name, $args),
            in_array($name, ['elseauth', 'elseguest'], true) => $this->replaceBlock($this->authentication($token, substr($name, 4), $args)),
            in_array($name, ['endcan', 'endcannot', 'endcanany', 'endauth', 'endguest'], true) => array_pop($this->blocks),
            // `@empty` without arguments belongs to `@forelse`.
            in_array($name, self::NEUTRAL_OPEN, true), $name === 'empty' && $token->arguments !== null => $this->blocks[] = null,
            in_array($name, self::NEUTRAL_CLOSE, true) => array_pop($this->blocks),
            $name === 'else' => $this->otherwise(),
            $name === 'section' => $this->section($args),
            in_array($name, ['endsection', 'stop', 'show', 'append', 'overwrite'], true) => array_pop($this->openSections),
            $name === 'method' => $this->spoof(Expressions::string($args[0] ?? null)),
            $name === 'csrf' => $this->form === null ? null : $this->form['csrf'] = true,
            $name === 'livewire' => $this->livewireDirective($token, $args),
            in_array($name, ['foreach', 'forelse', 'for', 'while'], true) => $this->loops[] = true,
            in_array($name, ['endforeach', 'endforelse', 'endfor', 'endwhile'], true) => array_pop($this->loops),
            $name === 'empty' => $this->emptyBranch(),
            in_array($name, ['component', 'componentfirst'], true) => $this->component($token, $name, $args),
            in_array($name, ['endcomponent', 'endcomponentfirst', 'endcomponentclass'], true) => array_pop($this->openComponents),
            $name === 'slot' => $this->slot(Expressions::string($args[0] ?? null)),
            default => $this->inclusion($token, $name, $args),
        };
    }

    /**
     * @param  list<Expr>  $args
     * @return array<string, mixed>
     */
    private function ability(Token $token, string $directive, array $args): array
    {
        $first = $args[0] ?? null;
        $abilities = $first instanceof Expr\Array_
            ? array_filter(array_map(static fn ($item) => Expressions::string($item->value), $first->items))
            : array_filter([Expressions::string($first)]);

        $subject = $args[1] ?? null;
        if ($subject instanceof Expr\Array_) {
            $subject = $subject->items[0]->value ?? null;
        }

        return array_filter([
            'directive' => $directive,
            'ability' => implode(',', $abilities),
            'model' => Expressions::className($subject),
            'variable' => $subject instanceof Expr\Variable && is_string($subject->name) ? $subject->name : null,
            'negated' => $directive === 'cannot' ? true : null,
            'line' => $this->source->line($token->offset),
        ], static fn ($v): bool => $v !== null && $v !== '');
    }

    /**
     * @param  list<Expr>  $args
     * @return array<string, mixed>
     */
    private function authentication(Token $token, string $directive, array $args): array
    {
        return array_filter([
            'directive' => $directive,
            'guard' => Expressions::string($args[0] ?? null),
            'negated' => $directive === 'guest' ? true : null,
            'line' => $this->source->line($token->offset),
        ], static fn ($v): bool => $v !== null);
    }

    /** @param  list<Expr>  $args */
    private function role(Token $token, array $args, string $kind, string $condition, bool $negated): void
    {
        if ($kind === 'end') {
            array_pop($this->blocks);

            return;
        }
        $frame = array_filter([
            'directive' => ($negated ? 'unless' : '').$condition,
            'condition' => $condition,
            'negated' => $negated ?: null,
            'line' => $this->source->line($token->offset),
        ], static fn ($v): bool => $v !== null) + ['values' => RoleDirectives::values($args[0] ?? null)];

        if ($kind === 'else') {
            // An `@else…` branch also means every earlier condition failed.
            $previous = array_pop($this->blocks);
            if ($previous !== null) {
                $earlier = $previous['earlier'] ?? [];
                unset($previous['earlier']);
                $previous['negated'] = ! ($previous['negated'] ?? false);
                $frame['earlier'] = [...$earlier, $previous];
            }
        }
        $this->blocks[] = $frame;
    }

    /** @param  array<string, mixed>  $frame */
    private function replaceBlock(array $frame): void
    {
        array_pop($this->blocks);
        $this->blocks[] = $frame;
    }

    /** `@else` inside a guard means the opposite of the guard. */
    private function otherwise(): void
    {
        $frame = array_pop($this->blocks);
        if ($frame !== null) {
            if ($frame['negated'] ?? false) {
                unset($frame['negated']);
            } else {
                $frame['negated'] = true;
            }
        }
        $this->blocks[] = $frame;
    }

    /** @return list<array<string, mixed>> */
    private function guards(): array
    {
        $guards = [];
        foreach (array_filter($this->blocks) as $frame) {
            $earlier = $frame['earlier'] ?? [];
            unset($frame['earlier']);
            $guards = [...$guards, ...$earlier, $frame];
        }

        return $guards;
    }

    /** @param  list<Expr>  $args */
    private function section(array $args): void
    {
        $name = Expressions::string($args[0] ?? null) ?? '';
        if ($name !== '') {
            $this->sections[] = $name;
        }
        if (count($args) < 2) {
            $this->openSections[] = $name; // `@section('title', 'x')` has no block
        }
    }

    /** @param  list<Expr>  $args */
    private function livewireDirective(Token $token, array $args): void
    {
        $first = $args[0] ?? null;
        if ($first === null) {
            return;
        }
        $line = $this->source->line($token->offset);
        $name = Expressions::string($first);
        $class = Expressions::className($first);
        if ($name !== null) {
            $this->livewire[] = $name;
            $this->include($name, 'livewire', $line);
        } elseif ($class !== null) {
            $this->include($class, 'livewire', $line, class: $class);
        } else {
            $this->include((new Standard)->prettyPrintExpr($first), 'livewire', $line, dynamic: true);
        }
    }

    private function livewireTag(string $name, int $line): void
    {
        $this->livewire[] = $name;
        // Livewire compiles these two tags to its asset directives.
        if (! in_array($name, ['', 'styles', 'scripts', 'scriptconfig', 'scriptConfig'], true)) {
            $this->include($name, 'livewire', $line, dynamic: $name === 'dynamic-component' || $name === 'is');
        }
    }

    private function emptyBranch(): void
    {
        if ($this->loops !== []) {
            $this->loops[array_key_last($this->loops)] = false;
        }
    }

    /**
     * `@component` and `@componentFirst`. A class component takes its data third, after the alias.
     *
     * @param  list<Expr>  $args
     */
    private function component(Token $token, string $name, array $args): void
    {
        $line = $this->source->line($token->offset);
        $first = $args[0] ?? null;
        $count = count($this->includes);

        if ($name === 'component') {
            $class = Expressions::className($first);
            $this->include($class ?? Expressions::string($first), 'component', $line, class: $class, passes: $this->dataKeys($args[$class === null ? 1 : 2] ?? null));
        } elseif ($first instanceof Expr\Array_) {
            foreach ($first->items as $item) {
                $this->include(Expressions::string($item->value), 'componentFirst', $line, true, true, passes: $this->dataKeys($args[1] ?? null));
            }
        }

        $added = count($this->includes) - $count;
        $this->openComponents[] = $added === 0 ? [] : range($count, $count + $added - 1);
    }

    /** @return list<string> the literal keys of an array of data, sorted */
    private function dataKeys(?Expr $data): array
    {
        $keys = [];
        foreach ($data instanceof Expr\Array_ ? $data->items : [] as $item) {
            $keys[] = Expressions::string($item->key);
        }

        return $this->names($keys);
    }

    private function slot(?string $name): void
    {
        foreach ($this->openComponents === [] ? [] : $this->openComponents[array_key_last($this->openComponents)] as $index) {
            $this->includes[$index]['passes'] = $this->names([...$this->includes[$index]['passes'], $name]);
        }
    }

    /**
     * @param  list<?string>  $names
     * @return list<string>
     */
    private function names(array $names): array
    {
        $names = array_values(array_unique(array_filter($names, static fn (?string $name): bool => $name !== null && $name !== '')));
        sort($names, SORT_STRING);

        return $names;
    }

    /** @param  list<Expr>  $args */
    private function inclusion(Token $token, string $name, array $args): void
    {
        $line = $this->source->line($token->offset);
        $view = fn (?Expr $expr, string $directive, bool $optional = false, bool $inferred = false) => $this->include(Expressions::string($expr), $directive, $line, $optional, $inferred);

        if ($name === 'extends') {
            $this->layout ??= Expressions::string($args[0] ?? null);
        }

        match ($name) {
            'extends' => $view($args[0] ?? null, 'extends'),
            'include' => $view($args[0] ?? null, 'include'),
            'includeisolated' => $view($args[0] ?? null, 'includeIsolated'),
            'includeif' => $view($args[0] ?? null, 'includeIf', true),
            'includewhen' => $view($args[1] ?? null, 'includeWhen'),
            'includeunless' => $view($args[1] ?? null, 'includeUnless'),
            'each' => [$view($args[0] ?? null, 'each'), $view($args[3] ?? null, 'each')],
            'includefirst' => ($args[0] ?? null) instanceof Expr\Array_
                ? array_map(fn ($item) => $view($item->value, 'includeFirst', true, true), $args[0]->items)
                : null,
            default => null,
        };
    }

    /** @param  ?list<string>  $passes */
    private function include(?string $view, string $directive, int $line, bool $optional = false, bool $inferred = false, ?string $class = null, ?array $passes = null, bool $dynamic = false): void
    {
        // `raw|…` is `@each`'s literal-string form, not a view.
        if ($view === null || $view === '' || str_starts_with($view, 'raw|')) {
            return;
        }
        $this->includes[] = [
            'view' => $dynamic ? $view : str_replace('/', '.', $view),
            'class' => $class,
            'dynamic' => $dynamic,
            'passes' => $passes,
            'in_loop' => in_array(true, $this->loops, true),
            'directive' => $directive,
            'line' => $line,
            'guards' => $this->guards(),
            'optional' => $optional,
            'inferred' => $inferred,
        ];
    }

    private function open(Token $token, int $index): void
    {
        $tag = $token->name;
        $line = $this->source->line($token->offset);

        if (str_starts_with($tag, 'x-')) {
            $component = substr($tag, 2);
            if ($component !== 'slot' && $component !== 'dynamic-component' && ! str_starts_with($component, 'slot:')) {
                $this->include($component, 'x', $line);
            }
        } elseif (str_starts_with($tag, 'livewire:')) {
            $this->livewireTag(substr($tag, 9), $line);
        }

        if ($tag === 'form') {
            $this->openForm($token, $index);

            return;
        }
        if ($tag === 'input') {
            $this->input($token, $line);
        }

        $this->wire($token, $index, $line);

        // HTML cannot nest `<a>`, so a new one ends the last: `@if` branches can each open one and close it once.
        if ($tag === 'a') {
            $this->link = ! $token->selfClosing && $this->leads($token) ? ['a', 1] : ($token->selfClosing ? $this->link : null);
        } else {
            $this->link = $this->enter($this->link, $token, str_starts_with($tag, 'x-') && $this->leads($token));
        }
        // `<x-form>`, `<x-forms.ajax-form>`, `<x-filament-panels::form>`: the component holds the `<form>`.
        $this->componentForm = $this->enter($this->componentForm, $token, str_starts_with($tag, 'x-')
            && (preg_match('/[-.:]form$/', $tag) === 1 || $this->wireAction($token, 'submit') !== null));

        $href = $this->targetOf($token, 'href');
        if (($tag === 'a' || str_starts_with($tag, 'x-')) && $href !== false) {
            if ($href !== null) {
                $this->add($token, [$line], 'link', 'GET', $href, $this->labelOf($token, $index));
            }

            return;
        }

        $type = strtolower($token->attributes['type'] ?? '');
        $isButton = ($tag === 'button' && ($type === '' || $type === 'submit'))
            || (str_starts_with($tag, 'x-') && str_ends_with($tag, 'button') && ($type === '' || $type === 'submit'));
        if ($isButton) {
            $this->submitter($token, $line, $this->labelOf($token, $index));
        }
        if ($tag === 'button') {
            $this->scriptButton($token, $index, $line, $type);
        }
    }

    /** Whether clicking a link leaves the page as it is shown: not `#...` and not `javascript:`. */
    private function leads(Token $token): bool
    {
        if (isset($token->attributes[':href'])) {
            return true;
        }
        $href = trim($token->attributes['href'] ?? '');

        return $href !== '' && ! str_starts_with($href, '#') && ! str_starts_with(strtolower($href), 'javascript:');
    }

    /**
     * A `<button>` that no form or Livewire handles is left to a script (ADR 0039).
     *
     * @param  string  $type  the lower-cased `type` attribute
     */
    private function scriptButton(Token $token, int $index, int $line, string $type): void
    {
        $attributes = $token->attributes;
        $submits = $type === '' || $type === 'submit';
        if (! $submits && $type !== 'button') {
            return;
        }
        // A form, here, named by `form=`, or opened by a helper, takes the click.
        if ($submits && ($this->form !== null || isset($attributes['form']) || $this->helperForm || $this->componentForm !== null)) {
            return;
        }
        foreach (array_keys($attributes) as $name) {
            if (str_starts_with((string) $name, 'wire:')) {
                return;
            }
        }
        if (isset($attributes['formaction']) || isset($attributes['data-bs-dismiss']) || isset($attributes['data-dismiss'])) {
            return;
        }
        // A component's button: its type and handlers come from whoever uses the component.
        if (preg_match('/\$attributes\b/', substr($this->source->code, $token->offset, $token->end - $token->offset)) === 1) {
            return;
        }
        if ($this->link !== null) {
            return;
        }
        if ($this->innerText($token, $index)->isEmpty() && $this->labels->attribute($attributes, ['aria-label', 'title']) === null) {
            return;
        }

        $opens = $this->modal($attributes);
        $id = $attributes['id'] ?? '';
        $data = array_values(array_filter(array_keys($attributes), static fn (int|string $name): bool => str_starts_with((string) $name, 'data-')));
        sort($data, SORT_STRING);

        $this->add($token, [$line], 'button', 'JS', null, $this->labelOf($token, $index), array_filter(
            ['handler' => 'script', 'opens' => $opens, 'data' => $data],
        ), $opens ?? (preg_match('/^[\w:.-]+$/', $id) === 1 ? "#{$id}" : null));
    }

    /**
     * @param  array<string, string>  $attributes
     * @return string|null the literal `#id` of the modal the button toggles
     */
    private function modal(array $attributes): ?string
    {
        foreach (['data-bs-', 'data-'] as $prefix) {
            $target = $attributes["{$prefix}target"] ?? '';
            if (($attributes["{$prefix}toggle"] ?? '') === 'modal' && preg_match('/^#[\w:.-]+$/', $target) === 1) {
                return $target;
            }
        }

        return null;
    }

    private function openForm(Token $token, int $index): void
    {
        $this->closeForm($token->offset);
        $this->form = [
            'token' => $token,
            'line' => $this->source->line($token->offset),
            'method' => strtoupper(trim($token->attributes['method'] ?? '')) === 'POST' ? 'POST' : 'GET',
            'spoof' => null,
            'wire' => $this->wireAction($token, 'submit'),
            'buttons' => [],
            'hint' => null,
            'csrf' => false,
            'guards' => $this->guards(),
            'section' => $this->openSections === [] ? null : end($this->openSections),
        ];
        if ($token->selfClosing) {
            $this->closeForm($token->end);
        }
    }

    private function input(Token $token, int $line): void
    {
        $type = strtolower($token->attributes['type'] ?? 'text');
        if (($token->attributes['name'] ?? '') === '_method') {
            $this->spoof($token->attributes['value'] ?? null);
        } elseif (($token->attributes['name'] ?? '') === '_token' && $this->form !== null) {
            $this->form['csrf'] = true;
        } elseif ($type === 'submit' || $type === 'image') {
            $this->submitter($token, $line, $this->labels->attribute($token->attributes));
        } elseif ($type !== 'hidden' && $this->form !== null) {
            $this->form['hint'] ??= $this->labels->attribute($token->attributes, ['aria-label', 'placeholder']);
        }
    }

    private function spoof(?string $method): void
    {
        $method = strtoupper(trim((string) $method));
        if ($this->form !== null && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
            $this->form['spoof'] = $method;
        }
    }

    private function submitter(Token $token, int $line, ?Label $label): void
    {
        // Outside a form, `form=` names the owner; inside one the button stays with it, so that its id is kept.
        // A component may use the name for something else.
        $detached = $this->form === null && in_array($token->name, ['button', 'input'], true) && isset($token->attributes['form']);
        if ($this->form === null && ! $detached) {
            return;
        }
        $button = [
            'token' => $token,
            'line' => $line,
            'label' => $label,
            'guards' => $this->guards(),
            'section' => $this->openSections === [] ? null : end($this->openSections),
        ];
        if ($detached) {
            $this->detached[] = $button;
        } else {
            $this->form['buttons'][] = $button;
        }
    }

    /** @param  int  $end  where the form's body ends: its closing tag, the next form or the end of the view */
    private function closeForm(int $end): void
    {
        $form = $this->form;
        if ($form === null) {
            return;
        }
        $this->form = null;
        $token = $form['token'];
        $method = $form['spoof'] ?? $form['method'];
        $flags = $form['spoof'] === null ? [] : ['spoofed' => true];
        // Echoes are not tokens, so `{{ csrf_field() }}` is looked for in the body's text.
        $body = substr($this->source->code, $token->end, max(0, $end - $token->end));
        if ($method !== 'GET' && ! $form['csrf'] && preg_match('/\bcsrf_(?:field|token)\s*\(/', $body) !== 1) {
            $flags['csrf'] = false;
        }
        $this->forms[] = [...$form, 'method' => $method, 'flags' => $flags, 'joined' => []];
    }

    /** Gives each `form=` submitter to the form with that `id` in this view; with none, it is left out. */
    private function formElements(): void
    {
        foreach ($this->detached as $button) {
            $owner = $button['token']->attributes['form'];
            foreach ($this->forms as $index => $form) {
                if ($owner !== '' && ($form['token']->attributes['id'] ?? null) === $owner) {
                    $this->forms[$index]['joined'][] = $button;

                    break;
                }
            }
        }
        foreach ($this->forms as $form) {
            $this->formElement($form);
        }
    }

    /**
     * A form is represented by its submit buttons, or by itself when it has none inside. A button that joined it with
     * `form=` adds to that and changes no id (ADR 0039).
     *
     * @param  array<string, mixed>  $form
     */
    private function formElement(array $form): void
    {
        $token = $form['token'];
        $method = $form['method'];
        $flags = $form['flags'];
        $inside = $form['buttons'];
        $joined = $form['joined'];
        $first = $inside[0] ?? $joined[0] ?? null;

        if ($form['wire'] !== null) {
            $this->elements[] = new ViewElement(
                $token->offset,
                $first === null ? [$form['line']] : [$form['line'], $first['line']],
                'livewire', 'POST', null,
                $first['label'] ?? $this->labels->attribute($token->attributes) ?? $form['hint'],
                $form['guards'],
                ['livewire' => $this->call($token, 'submit', $form['wire']), 'section' => $form['section']],
            );

            return;
        }

        $action = $this->targetOf($token, 'action');
        // No `action` submits to the current URL, which the view does not name.
        $action = $action === false ? new Target(Target::DYNAMIC) : $action;

        foreach ($inside as $button) {
            $this->buttonElement($button, $form, $action);
        }
        // Without a button inside, the form stays the element; only a joined button with its own target or method is one.
        $plain = [];
        foreach ($joined as $button) {
            $attributes = $button['token']->attributes;
            if ($inside === [] && ! isset($attributes['formaction']) && ! isset($attributes['formmethod'])) {
                $plain[] = $button;
            } else {
                $this->buttonElement($button, $form, $action, joined: true);
            }
        }

        if ($inside === [] && $action !== null) {
            $button = $plain[0] ?? null;
            // One button's guards apply to the form; several can differ, so then only the form's own do.
            $guards = count($plain) === 1 ? array_values(array_unique([...$form['guards'], ...$button['guards']], SORT_REGULAR)) : $form['guards'];
            $this->elements[] = new ViewElement(
                $token->offset, $button === null ? [$form['line']] : [$form['line'], $button['line']], 'form', $method, $action,
                $button['label'] ?? $this->labels->attribute($token->attributes, ['aria-label', 'title']) ?? $form['hint'] ?? $this->labels->attribute($token->attributes, ['name']),
                $guards,
                [...$flags, 'section' => $form['section']],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $button
     * @param  array<string, mixed>  $form
     */
    private function buttonElement(array $button, array $form, ?Target $action, bool $joined = false): void
    {
        $own = $this->targetOf($button['token'], 'formaction');
        $target = $own === false ? $action : $own;
        if ($target === null) {
            return;
        }
        $override = strtoupper($button['token']->attributes['formmethod'] ?? '');
        $this->elements[] = new ViewElement(
            $button['token']->offset,
            [$button['line'], $form['line']],
            'button',
            in_array($override, ['GET', 'POST'], true) ? $override : $form['method'],
            $target, $button['label'], $button['guards'],
            [...$form['flags'], 'section' => $button['section']],
            joined: $joined,
        );
    }

    private function wire(Token $token, int $index, int $line): void
    {
        foreach (['click', 'submit'] as $event) {
            $action = $this->wireAction($token, $event);
            if ($action !== null) {
                $this->add($token, [$line], 'livewire', 'POST', null, $this->labelOf($token, $index), ['livewire' => $this->call($token, $event, $action)]);
            }
        }
    }

    /** @return array{event: string, action: string, computed?: true} `computed` when the name is only the start of one */
    private function call(Token $token, string $event, string $action): array
    {
        foreach ($token->attributes as $name => $value) {
            if (($name === "wire:{$event}" || str_starts_with((string) $name, "wire:{$event}.")) && preg_match('/^\s*'.preg_quote($action, '/').'\{\{/', $value) === 1) {
                return ['event' => $event, 'action' => $action, 'computed' => true];
            }
        }

        return ['event' => $event, 'action' => $action];
    }

    /** The method named by `wire:<event>[.modifiers]="method(...)"`. */
    private function wireAction(Token $token, string $event): ?string
    {
        foreach ($token->attributes as $name => $value) {
            if (($name === "wire:{$event}" || str_starts_with($name, "wire:{$event}.")) && preg_match('/^\s*(\$?[A-Za-z_][\w.]*)/', $value, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /** @return Target|false|null false when the attribute is absent, null when it leaves the app */
    private function targetOf(Token $token, string $attribute): Target|false|null
    {
        if (isset($token->attributes[":{$attribute}"]) && str_starts_with($token->name, 'x-')) {
            return $this->targets->parse($token->attributes[":{$attribute}"], bound: true);
        }
        if (! isset($token->attributes[$attribute])) {
            return false;
        }

        return $this->targets->parse($token->attributes[$attribute]);
    }

    /**
     * @param  list<int>  $lines
     * @param  array<string, mixed>  $meta
     */
    private function add(Token $token, array $lines, string $kind, string $method, ?Target $target, ?Label $label, array $meta = [], ?string $hint = null): void
    {
        $this->elements[] = new ViewElement(
            $token->offset, $lines, $kind, $method, $target, $label, $this->guards(),
            [...$meta, 'section' => $this->openSections === [] ? null : end($this->openSections)],
            $hint,
        );
    }

    private function labelOf(Token $token, int $index): ?Label
    {
        $text = $this->innerText($token, $index);

        return ! $text->isEmpty() ? $text : $this->labels->attribute($token->attributes);
    }

    /** The visible text between a tag and its closing tag. */
    private function innerText(Token $token, int $index): Label
    {
        $text = new Label('');
        if (! $token->selfClosing) {
            $depth = 0;
            for ($i = $index + 1, $count = count($this->tokens); $i < $count; $i++) {
                $next = $this->tokens[$i];
                if ($next->name !== $token->name || $next->type === Token::DIRECTIVE) {
                    continue;
                }
                if ($next->type === Token::OPEN) {
                    $depth += $next->selfClosing ? 0 : 1;
                } elseif ($depth-- === 0) {
                    $text = $this->labels->text(substr($this->source->labelCode, $token->end, $next->offset - $token->end));
                    break;
                }
            }
        }

        return $text;
    }
}
