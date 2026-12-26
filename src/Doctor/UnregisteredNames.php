<?php

namespace Mapit\Doctor;

use Mapit\Support\ConditionKind;

/**
 * What the doctor adds for a route name with no route that shares a prefix with a route file the run did not
 * register (ADR 0042, "Names of a route file that was not registered"). It never says that the file holds the name.
 * The viewer words the same sentences (`groupNotRegistered` in `viewer.js`): change both.
 */
final class UnregisteredNames
{
    /** Where the names the file holds can be seen without loading it. */
    private const FROM_CODE = 'look for the name among the routes read from the code (marked inferred; --no-static-fallback leaves them out)';

    /**
     * The sentences that follow "route('x') has no route in this run.", and the fix.
     *
     * @param  array<string, mixed>  $target  the `target` of an unresolved entry with `reason: group_not_registered`, or its `unregistered` when `may_be_generated` is named first
     * @return array{message: string, fix: string}
     */
    public static function describe(array $target): array
    {
        $file = (string) ($target['route_file'] ?? '');
        $computed = ($target['computed'] ?? false) === true;
        $condition = is_string($target['condition'] ?? null) ? $target['condition'] : null;
        $site = $condition === null ? null : ($target['site'] ?? null);
        $when = $site === null ? '.' : ': '.($computed ? 'it loads' : 'they load')." only when {$condition} ({$site['file']}:{$site['line']}).";

        $message = $computed
            ? "The name is built by app code, so it may point to a route in {$file}, which is not registered here{$when}"
            : "The routes of {$file} are not registered here{$when}";

        $fix = match ($site['kind'] ?? null) {
            ConditionKind::REQUEST_HOST => 'Run php artisan mapit:scan --host=<your host> to load the file, or '.self::FROM_CODE.'.',
            null => "Find out why {$file} does not load here, or ".self::FROM_CODE.'. If it loads only for one host, mapit:scan --host=<your host> may load it.',
            default => 'Check that condition for the environment you mean, or '.self::FROM_CODE.'.',
        };

        return ['message' => $message, 'fix' => $fix];
    }
}
