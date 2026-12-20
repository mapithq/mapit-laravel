<?php

namespace Mapit\Support;

/** A relative reference resolved against a path the way a browser does it (RFC 3986, never above `/`). */
final class RelativeUrl
{
    /**
     * @param  string  $base  the path of the page: `/{locale}/v2/products`
     * @param  string  $reference  as written: `contact-us`, `./x`, `../x?page=2`
     * @return string the path asked for, with no query, fragment or trailing slash
     */
    public static function resolve(string $base, string $reference): string
    {
        // A browser reads `\` as `/`.
        $path = str_replace('\\', '/', (string) preg_split('/[?#]/', $reference, 2)[0]);
        if ($path === '') {
            return $base;
        }
        // The last segment of the base is the page itself, not a folder.
        $segments = str_starts_with($path, '/') ? [] : array_slice(explode('/', $base), 1, -1);
        foreach (explode('/', $path) as $segment) {
            $dots = str_ireplace('%2e', '.', $segment);
            if ($dots === '..') {
                array_pop($segments);
            } elseif ($dots !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }

        // `.` and `..` leave a folder, which has no trailing slash as a route URI.
        return '/'.trim(implode('/', $segments), '/');
    }
}
