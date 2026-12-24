<?php

use Mapit\Support\SourceLines;

it('does not split inside an Arabic letter that holds the byte 0x85', function () {
    expect(SourceLines::split("<?php\n// رقم الطلب\nDB::table('orders')->insert(\$rows);\n"))
        ->toBe(['<?php', '// رقم الطلب', "DB::table('orders')->insert(\$rows);", '']);
});

it('splits on CRLF, LF and a lone CR as PHP counts lines', function () {
    expect(SourceLines::split("a\r\nb\nc\rd\r\r\ne"))->toBe(['a', 'b', 'c', 'd', '', 'e']);
});

it('splits a file that is not valid UTF-8', function () {
    expect(SourceLines::split("// \xFF\x85\n\xC3("))->toBe(["// \xFF\x85", "\xC3("]);
});

it('keeps a form feed, a vertical tab and Unicode separators inside their line', function () {
    $line = "a\fb\x0Bc\u{0085}d\u{2028}e\u{2029}f";

    expect(SourceLines::split($line))->toBe([$line]);
});

it('returns one empty line for an empty source', function () {
    expect(SourceLines::split(''))->toBe(['']);
});
