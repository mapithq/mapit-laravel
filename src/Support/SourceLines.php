<?php

namespace Mapit\Support;

/**
 * The lines of a text, numbered the way PHP counts them: they end at `\r\n`, `\n` or `\r` only.
 *
 * Not `\R`: without the `u` flag it also matches the byte 0x85, which is part of some UTF-8 letters
 * (the Arabic meem is D9 85), and with it a file that is not valid UTF-8 cannot be split at all.
 */
final class SourceLines
{
    /** @return list<string> */
    public static function split(string $source): array
    {
        return preg_split('/\r\n|\r|\n/', $source) ?: [];
    }
}
