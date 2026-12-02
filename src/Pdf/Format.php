<?php

declare(strict_types=1);

namespace Folio\Pdf;

use Folio\Util\Fmt;

/**
 * PDF serialization helpers. Port of num/ser/pdfText in folio/src/pdf.js.
 */
final class Format
{
    public static function num(float|int $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        $f = (float) $n;
        if ($f == (int) $f && abs($f) < 1e15 && !is_nan($f) && !is_infinite($f)) {
            return (string) (int) $f;
        }
        $s = Fmt::toFixed($f, 4);
        if (str_contains($s, '.')) {
            $s = rtrim($s, '0');
            $s = rtrim($s, '.');
        }

        return $s === '-0' ? '0' : $s;
    }

    public static function serialize(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_int($v) || is_float($v)) {
            return self::num($v);
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_string($v)) {
            return $v; // names ('/Foo') and raw tokens
        }
        if ($v instanceof Ref) {
            return $v->n . ' 0 R';
        }
        if ($v instanceof Raw) {
            return $v->s;
        }
        if ($v instanceof PdfString) {
            return self::text($v->s);
        }
        if (is_array($v)) {
            if (array_key_exists('raw', $v) && count($v) === 1) {
                return (string) $v['raw'];
            }
            if (array_is_list($v)) {
                return '[' . implode(' ', array_map(fn ($x) => self::serialize($x), $v)) . ']';
            }
            $s = '<<';
            foreach ($v as $k => $x) {
                if ($x !== null) {
                    $s .= '/' . $k . ' ' . self::serialize($x) . ' ';
                }
            }

            return rtrim($s) . '>>';
        }
        throw new \RuntimeException('Cannot serialize ' . get_debug_type($v));
    }

    public static function text(string $s): string
    {
        // UTF-16BE hex with BOM. Matches the JS loop exactly: uppercase BOM,
        // lowercase per-code-unit hex (astral chars become surrogate pairs).
        $h = 'FEFF';
        $h .= bin2hex(mb_convert_encoding($s, 'UTF-16BE', 'UTF-8'));

        return '<' . $h . '>';
    }
}
