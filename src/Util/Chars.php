<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * UTF-8 helpers. Mirrors JavaScript string iteration (code points).
 */
final class Chars
{
    /**
     * Split a UTF-8 string into an array of single characters (code points).
     * Invalid byte sequences are passed through byte-by-byte (never dropped).
     *
     * @return string[]
     */
    public static function split(string $s): array
    {
        if ($s === '') {
            return [];
        }
        $out = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        if ($out === false) {
            // Invalid UTF-8: fall back to byte splitting.
            return str_split($s);
        }

        return $out;
    }

    /**
     * Yield [char, codepoint] pairs for a UTF-8 string.
     *
     * @return iterable<array{string,int}>
     */
    public static function each(string $s): iterable
    {
        foreach (self::split($s) as $ch) {
            yield [$ch, self::ord($ch)];
        }
    }

    /**
     * Yield code points for a UTF-8 string.
     *
     * @return iterable<int>
     */
    public static function codepoints(string $s): iterable
    {
        foreach (self::split($s) as $ch) {
            yield self::ord($ch);
        }
    }

    /**
     * Code point of a single UTF-8 character (JS codePointAt semantics for
     * lone/invalid bytes: return the byte value).
     */
    public static function ord(string $ch): int
    {
        if ($ch === '') {
            return 0;
        }
        $b0 = ord($ch[0]);
        if ($b0 < 0x80) {
            return $b0;
        }
        $cp = mb_ord($ch, 'UTF-8');
        if ($cp === false) {
            return $b0;
        }

        return $cp;
    }

    /**
     * Encode a code point as UTF-8 (JS String.fromCodePoint semantics for
     * the valid range; out-of-range values become U+FFFD).
     */
    public static function chr(int $cp): string
    {
        if ($cp < 0 || $cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
            return "\u{FFFD}";
        }

        return mb_chr($cp, 'UTF-8');
    }

    /**
     * Number of code points in a UTF-8 string.
     */
    public static function length(string $s): int
    {
        if ($s === '') {
            return 0;
        }
        $n = @mb_strlen($s, 'UTF-8');
        if ($n === false) {
            return strlen($s);
        }

        return $n;
    }
}
