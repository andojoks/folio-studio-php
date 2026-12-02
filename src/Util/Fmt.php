<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * Number formatting helpers. These intentionally mirror the JavaScript
 * engine's formatting so PHP output is byte-identical to the JS output.
 */
final class Fmt
{
    /**
     * Exact mirror of JavaScript Number.prototype.toFixed(n).
     * Rounds the exact binary value, half away from zero.
     */
    public static function toFixed(float|int $v, int $n): string
    {
        $f = (float) $v;
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'Infinity' : '-Infinity';
        }
        if ($n < 0 || $n > 100) {
            throw new \RangeException('toFixed() digits argument must be between 0 and 100');
        }
        // Note: (-0).toFixed() has no sign in JS; only truly negative
        // values (even those rounding to zero) keep the sign.
        $sign = '';
        if ($f < 0) {
            $sign = '-';
            $f = -$f;
        }
        if ($f >= 1e21) {
            return $sign === '-' ? '-' . self::str($f) : self::str($f);
        }
        if ($f == 0.0) {
            return $n > 0 ? '0.' . str_repeat('0', $n) : '0';
        }
        [$digits, $exp] = self::exactDecimal($f); // value = 0.digits * 10^exp
        $k = strlen($digits);
        // Split into integer part (first $exp digits) and fraction (rest).
        if ($exp <= 0) {
            $int = '0';
            $frac = str_repeat('0', -$exp) . $digits;
        } elseif ($exp >= $k) {
            $int = $digits . str_repeat('0', $exp - $k);
            $frac = '';
        } else {
            $int = substr($digits, 0, $exp);
            $frac = substr($digits, $exp);
        }
        $int = ltrim($int, '0');
        if ($int === '') {
            $int = '0';
        }
        // Round the fraction to $n digits (half away from zero).
        $frac = str_pad($frac, $n + 1, '0');
        $keep = substr($frac, 0, $n);
        $roundUp = ((int) ($frac[$n] ?? '0')) >= 5;
        if ($roundUp) {
            if ($n === 0) {
                $keep = '';
                $int = self::incDec($int);
            } else {
                $arr = str_split($keep);
                $c = count($arr) - 1;
                while ($c >= 0) {
                    if ($arr[$c] === '9') {
                        $arr[$c] = '0';
                        $c--;
                    } else {
                        $arr[$c] = chr(ord($arr[$c]) + 1);
                        break;
                    }
                }
                if ($c < 0) {
                    $keep = str_repeat('0', $n);
                    $int = self::incDec($int);
                } else {
                    $keep = implode('', $arr);
                }
            }
        }

        return $n > 0 ? $sign . $int . '.' . $keep : $sign . $int;
    }

    /**
     * Layout/SVG formatting: toFixed(3) with trailing zeros trimmed.
     * Mirrors `fmt()` in folio/src/layout.js (note: "-0" is kept as-is).
     */
    public static function fmt(float|int $n): string
    {
        $s = self::toFixed((float) $n, 3);
        if (!str_contains($s, '.')) {
            return $s;
        }
        $s = rtrim($s, '0');
        $s = rtrim($s, '.');

        return $s;
    }

    /**
     * Glyph-path formatting: toFixed(2) with trailing zeros trimmed.
     * Mirrors `fmt()` in folio/src/font/ttf.js.
     */
    public static function fmt2(float|int $n): string
    {
        $s = self::toFixed((float) $n, 2);
        if (!str_contains($s, '.')) {
            return $s;
        }
        $s = rtrim($s, '0');
        $s = rtrim($s, '.');

        return $s;
    }

    /**
     * Mirror of JavaScript's Math.round (nearest, ties towards +Infinity).
     */
    public static function round(float|int $n): float
    {
        $f = (float) $n;
        if (is_nan($f) || is_infinite($f) || $f == 0.0) {
            return $f;
        }

        return floor($f + 0.5);
    }

    /**
     * Mirror of JavaScript's String(number): shortest round-trip form.
     */
    public static function str(float|int $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        $f = (float) $n;
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'Infinity' : '-Infinity';
        }
        if (self::isNegativeZero($f)) {
            return '0'; // JS String(-0) === "0"
        }
        if ($f == (int) $f && abs($f) < 1e15) {
            return (string) (int) $f;
        }
        // json_encode uses shortest round-trip representation (like JS).
        $s = json_encode($f);
        // Normalise exponent form: 1.0e+21 -> 1e+21 (JS style, keeps the +).
        $s = preg_replace('/\.0+(?=[eE])/', '', $s);

        return (string) $s;
    }

    /**
     * Mirror of JavaScript's String(value) for text content.
     */
    public static function jsString(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if ($v === true) {
            return 'true';
        }
        if ($v === false) {
            return 'false';
        }
        if ($v === 0.0 && self::isNegativeZero($v)) {
            return '0';
        }
        if (is_int($v) || is_float($v)) {
            return self::str($v);
        }
        if (is_array($v)) {
            return implode(',', array_map(fn ($x) => $x === null ? '' : self::jsString($x), array_values($v)));
        }

        return (string) $v;
    }

    /**
     * Mirror of JavaScript's parseFloat: parses a leading numeric prefix,
     * returns NAN when there is none.
     */
    public static function parseFloat(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = trim((string) $v);
        if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/', $s, $m)) {
            return (float) $m[0];
        }

        return NAN;
    }

    /**
     * Mirror of JavaScript's Number(value).
     */
    public static function toNumber(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if ($v === null) {
            return 0.0;
        }
        if ($v === true) {
            return 1.0;
        }
        if ($v === false) {
            return 0.0;
        }
        if (is_array($v)) {
            return self::toNumber(self::jsString($v));
        }
        $s = trim((string) $v);
        if ($s === '') {
            return 0.0;
        }
        if (preg_match('/^[+-]?Infinity$/', $s)) {
            return str_starts_with($s, '-') ? -INF : INF;
        }
        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $s)) {
            return (float) hexdec($s);
        }
        if (preg_match('/^0[bB][01]+$/', $s)) {
            return (float) bindec($s);
        }
        if (preg_match('/^0[oO][0-7]+$/', $s)) {
            return (float) octdec(substr($s, 2));
        }
        if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/', $s)) {
            return (float) $s;
        }

        return NAN;
    }

    /**
     * Mirror of JavaScript's `x | 0` (ToInt32).
     */
    public static function toInt32(mixed $v): int
    {
        $n = self::toNumber($v);
        if (!is_finite($n) || $n == 0) {
            return 0;
        }
        $i = fmod($n, 4294967296);
        if ($i < 0) {
            $i += 4294967296;
        }
        if ($i >= 2147483648) {
            $i -= 4294967296;
        }

        return (int) $i;
    }

    // ---- internals -----------------------------------------------------------------------------

    public static function isNegativeZero(float $f): bool
    {
        return $f == 0.0 && (pack('d', $f) === pack('d', -0.0));
    }

    private static function incDec(string $int): string
    {
        $arr = str_split($int);
        $c = count($arr) - 1;
        while ($c >= 0 && $arr[$c] === '9') {
            $arr[$c] = '0';
            $c--;
        }
        if ($c < 0) {
            return '1' . implode('', $arr);
        }
        $arr[$c] = chr(ord($arr[$c]) + 1);

        return implode('', $arr);
    }

    /** Multiply a decimal digit-string by a small int (<= 2^16). */
    private static function mulSmall(string $d, int $m): string
    {
        $carry = 0;
        $out = '';
        for ($i = strlen($d) - 1; $i >= 0; $i--) {
            $p = ((ord($d[$i]) - 48) * $m) + $carry;
            $out = chr(($p % 10) + 48) . $out;
            $carry = intdiv($p, 10);
        }
        while ($carry > 0) {
            $out = chr(($carry % 10) + 48) . $out;
            $carry = intdiv($carry, 10);
        }
        $out = ltrim($out, '0');

        return $out === '' ? '0' : $out;
    }

    /**
     * Exact decimal expansion of a positive double.
     *
     * @return array{string,int} [digits, exp] with value = 0.digits * 10^exp
     */
    private static function exactDecimal(float $f): array
    {
        $raw = pack('d', $f);
        static $le = null;
        if ($le === null) {
            $le = pack('S', 1) === "\x01\x00";
        }
        $u = $le ? unpack('Vlo/Vhi', $raw) : unpack('Nhi/Nlo', $raw);
        /** @var int $hi */
        $hi = $u['hi'];
        /** @var int $lo */
        $lo = $u['lo'];
        $expBits = ($hi >> 20) & 0x7FF;
        $fracHi = $hi & 0xFFFFF;
        if ($expBits === 0) {
            // Subnormal.
            $m = [$fracHi, $lo]; // 52-bit value as [hi20, lo32]
            $e = -1074;
        } else {
            $m = [$fracHi | 0x100000, $lo]; // 53-bit with implicit leading 1
            $e = $expBits - 1075;
        }
        // M as decimal string: hi * 2^32 + lo (chunked for speed).
        $mDec = self::mulSmall(self::mulSmall((string) $m[0], 65536), 65536);
        $mDec = self::addDec($mDec, (string) $m[1]);
        if ($e >= 0) {
            $d = $mDec;
            $q = intdiv($e, 16);
            $r = $e % 16;
            for ($i = 0; $i < $q; $i++) {
                $d = self::mulSmall($d, 65536);
            }
            if ($r > 0) {
                $d = self::mulSmall($d, 1 << $r);
            }
            $d = ltrim($d, '0');

            return [$d === '' ? '0' : $d, strlen($d === '' ? '0' : $d)];
        }
        $d = $mDec;
        $ne = -$e;
        $q = intdiv($ne, 6);
        $r = $ne % 6;
        for ($i = 0; $i < $q; $i++) {
            $d = self::mulSmall($d, 15625); // 5^6
        }
        if ($r > 0) {
            $d = self::mulSmall($d, 5 ** $r);
        }
        $d = ltrim($d, '0');
        if ($d === '') {
            $d = '0';
        }

        return [$d, strlen($d) + $e];
    }

    /** Add two non-negative decimal digit-strings. */
    private static function addDec(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $out = '';
        while ($i >= 0 || $j >= 0 || $carry) {
            $s = $carry;
            if ($i >= 0) {
                $s += ord($a[$i--]) - 48;
            }
            if ($j >= 0) {
                $s += ord($b[$j--]) - 48;
            }
            $out = chr(($s % 10) + 48) . $out;
            $carry = intdiv($s, 10);
        }
        $out = ltrim($out, '0');

        return $out === '' ? '0' : $out;
    }
}
