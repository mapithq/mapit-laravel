<?php

namespace Mapit\Blade;

use Mapit\Resolve\RouteMatcher;
use Mapit\Support\StaticFiles;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reads an `href` / `action` value. Anything not written out literally is dynamic:
 * a target is never guessed.
 */
final class TargetParser
{
    /** @param  list<string>  $domains  the route domains: a full URL on one is a link inside the app (ADR 0034) */
    public function __construct(private readonly ?string $appUrl = null, private readonly ?RouteHelpers $helpers = null, private readonly ?StaticFiles $static = null, private readonly array $domains = []) {}

    /**
     * @param  bool  $bound  `:href="..."`: the whole value is PHP
     * @return Target|null null when it leaves the app or goes nowhere (no element)
     */
    public function parse(string $value, bool $bound = false): ?Target
    {
        $value = trim($value);
        if ($bound) {
            return $this->expression($value);
        }
        // One echo, optionally followed by a literal query string or fragment.
        if (preg_match('/^\{\{(?!.*\{\{)(.*)\}\}([?#][^{]*)?$/s', $value, $m)
            || preg_match('/^\{!!(?!.*\{!!)(.*)!!\}([?#][^{]*)?$/s', $value, $m)) {
            return $this->expression($m[1]);
        }
        if (preg_match('/\{\{|\{!!|<\?|^@|^\$/', $value)) {
            return new Target(Target::DYNAMIC);
        }

        return $this->literal($value);
    }

    /** @param  bool  $asWritten  the browser gets the string as it is; false for `url()`, which makes it a root URL */
    private function literal(string $written, bool $asWritten = true): ?Target
    {
        [$value, $host, $routed] = $this->local($written) + [2 => false];
        if ($value === '' || $value[0] === '#' || str_starts_with($value, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $value)) {
            return null;
        }
        $path = trim(preg_split('/[?#]/', $value)[0], '/');
        if ($value[0] === '?') {
            return new Target(Target::DYNAMIC); // the current page
        }

        $relative = $asWritten && $value === $written && $value[0] !== '/' && $value[0] !== '\\';

        return new Target(
            $this->static?->isAsset($path) ? Target::ASSET : Target::URI, "/{$path}",
            raw: $host !== null || $relative ? $written : null, host: $host, routed: $routed, relative: $relative,
        );
    }

    /**
     * A full URL of the app's own, as the path it means; anything else unchanged. It is the app's own on
     * `APP_URL`'s host and base path, or on a route's domain. The host is kept when the app has route
     * domains, so the route is chosen as that host would choose it.
     *
     * @return array{0: string, 1: string|null, 2?: bool} the third is true for a URL that only a route domain makes the app's own
     */
    private function local(string $value): array
    {
        if (! preg_match('#^(https?:)?//#i', $value)) {
            return [$value, null];
        }
        // A browser reads `\` as `/`: `https://other.test\@admin.example.test` goes to `other.test`.
        $url = parse_url(str_replace('\\', '/', $value));
        $host = strtolower($url['host'] ?? '');
        $app = $this->appUrl === null ? [] : parse_url($this->appUrl);
        $path = $url['path'] ?? '';

        if ($host !== '' && strcasecmp($app['host'] ?? '', $host) === 0) {
            $base = rtrim($app['path'] ?? '', '/');
            if (($app['port'] ?? null) !== ($url['port'] ?? null)
                || ($base !== '' && $path !== $base && ! str_starts_with($path, "{$base}/"))) {
                return [$value, null];
            }

            return ['/'.ltrim(substr($path, strlen($base)), '/'), $this->domains === [] ? null : $host];
        }

        return $host !== '' && RouteMatcher::serves($this->domains, $host)
            ? ['/'.ltrim($path, '/'), $host, true]
            : [$value, null];
    }

    private function expression(string $code): ?Target
    {
        $expr = Expressions::arguments($code)[0] ?? null;
        if ($expr instanceof Expr\Ternary) {
            return new Target(Target::DYNAMIC, choices: $this->choices($expr));
        }

        return $this->call($expr);
    }

    /**
     * Which branch runs is unknown, but the ones written out are real destinations.
     *
     * @return list<Target>
     */
    private function choices(Expr\Ternary $ternary): array
    {
        $choices = [];
        foreach ([$ternary->if, $ternary->else] as $branch) {
            if ($branch instanceof Expr\Ternary) {
                array_push($choices, ...$this->choices($branch));

                continue;
            }
            $literal = Expressions::string($branch);
            $target = $literal !== null ? $this->literal($literal) : $this->call($branch);
            if ($target !== null && $target->kind !== Target::DYNAMIC) {
                $choices[] = $target;
            }
        }

        return $choices;
    }

    private function call(?Expr $expr): ?Target
    {
        if (! $expr instanceof Expr\FuncCall || ! $expr->name instanceof Name || $expr->isFirstClassCallable()) {
            return new Target(Target::DYNAMIC);
        }
        $args = array_map(static fn ($arg) => $arg->value, $expr->getArgs());
        $first = $args[0] ?? null;
        $params = isset($args[1]) ? (new Standard)->prettyPrintExpr($args[1]) : null;

        return match (strtolower($expr->name->toString())) {
            'route', 'to_route' => Expressions::string($first) === null
                ? new Target(Target::DYNAMIC)
                : new Target(Target::NAME, Expressions::string($first), $params),
            'url', 'secure_url' => Expressions::string($first) === null || isset($args[1])
                ? new Target(Target::DYNAMIC)
                : $this->literal(Expressions::string($first) === '' ? '/' : Expressions::string($first), asWritten: false),
            'action' => $this->action($first, $params),
            'asset', 'secure_asset', 'mix' => null,
            default => $this->helpers?->target($expr->name->getLast(), $args) ?? new Target(Target::DYNAMIC),
        };
    }

    /** Blade has no `use` statements, so only a namespaced class says which one is meant. */
    private function action(?Expr $expr, ?string $params): Target
    {
        $class = $method = null;
        if ($expr instanceof Expr\Array_ && count($expr->items) === 2) {
            $class = Expressions::className($expr->items[0]->value);
            $method = Expressions::string($expr->items[1]->value);
        } elseif (Expressions::className($expr) !== null) {
            [$class, $method] = [Expressions::className($expr), '__invoke'];
        } elseif (Expressions::string($expr) !== null) {
            [$class, $method] = array_pad(explode('@', ltrim(Expressions::string($expr), '\\'), 2), 2, '__invoke');
        }

        return $class !== null && $method !== null && str_contains($class, '\\')
            ? new Target(Target::ACTION, "{$class}@{$method}", $params)
            : new Target(Target::DYNAMIC);
    }
}
