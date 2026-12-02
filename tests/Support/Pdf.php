<?php

declare(strict_types=1);

namespace Folio\Tests\Support;

/**
 * Minimal PDF inspection helpers for the test suite: xref validation,
 * structural queries, and a compression-independent normalization
 * (inflate Flate streams, blank /Length + trailer /ID + startxref).
 */
final class Pdf
{
    /** @return array{offsets:array<int,int>,size:int}|null */
    public static function xref(string $pdf): ?array
    {
        $sx = strrpos($pdf, 'startxref');
        if ($sx === false) {
            return null;
        }
        $xoff = (int) trim(substr($pdf, $sx + 9));
        $lines = explode("\n", substr($pdf, $xoff));
        $parts = preg_split('/\s+/', trim($lines[1] ?? ''));
        if (($lines[0] ?? '') !== 'xref' || count($parts) < 2) {
            return null;
        }
        $count = (int) $parts[1];
        $offsets = [];
        for ($i = 0; $i < $count; $i++) {
            $offsets[$i] = (int) substr($lines[2 + $i] ?? '', 0, 10);
        }

        return ['offsets' => $offsets, 'size' => $count];
    }

    /** Every xref entry must point at its "N 0 obj" header. */
    public static function xrefValid(string $pdf): bool
    {
        $x = self::xref($pdf);
        if (!$x) {
            return false;
        }
        foreach ($x['offsets'] as $i => $off) {
            if ($i === 0) {
                continue;
            }
            if (substr($pdf, $off, strlen("$i 0 obj")) !== "$i 0 obj") {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int,array{dict:string,stream:?string}> object number => parsed body
     */
    public static function objects(string $pdf): array
    {
        $x = self::xref($pdf);
        $out = [];
        foreach ($x['offsets'] as $i => $off) {
            if ($i === 0) {
                continue;
            }
            $headEnd = strpos($pdf, "\n", $off);
            $p = $headEnd + 1;
            $dictEnd = strpos($pdf, 'endobj', $p);
            $chunk = substr($pdf, $p, $dictEnd - $p);
            $stream = null;
            $dict = trim($chunk);
            $si = strpos($chunk, "stream\n");
            if ($si !== false) {
                $dict = trim(substr($chunk, 0, $si));
                preg_match('/\/Length\s+(\d+)/', $dict, $m);
                $stream = substr($pdf, $p + $si + 7, (int) $m[1]);
            }
            $out[$i] = ['dict' => $dict, 'stream' => $stream];
        }

        return $out;
    }

    /** Inflate FlateDecode streams; leave images (DCT) as-is. */
    public static function inflate(?string $stream, string $dict): ?string
    {
        if ($stream === null) {
            return null;
        }
        if (str_contains($dict, '/FlateDecode')) {
            // Raw deflate (JS engine) or zlib-wrapped (PHP engine).
            $r = @gzinflate($stream);
            if ($r === false) {
                $r = @gzuncompress($stream);
            }
            if ($r === false) {
                throw new \RuntimeException('inflate failed');
            }

            return $r;
        }

        return $stream;
    }

    /**
     * Canonical form for golden comparison: object dicts with /Length blanked
     * and FlateDecode markers removed, streams inflated, trailer normalized.
     */
    public static function normalize(string $pdf): string
    {
        $out = [];
        foreach (self::objects($pdf) as $i => $o) {
            $dict = preg_replace('/\/Length\s+\d+/', '/Length N', $o['dict']);
            $dict = str_replace('/FlateDecode', '', $dict);
            $dict = trim(preg_replace('/\s+/', ' ', $dict));
            $out[] = "obj $i $dict";
            $stream = self::inflate($o['stream'], $o['dict']);
            if ($stream !== null) {
                $out[] = 'stream(' . strlen($stream) . '):' . $stream;
            }
        }
        $trailer = substr($pdf, strrpos($pdf, 'trailer'));
        $trailer = preg_replace('/\/ID \[<[^>]*> <[^>]*>\]/', '/ID [<ID> <ID>]', $trailer);
        $trailer = preg_replace('/startxref \d+/', 'startxref N', $trailer);
        $trailer = trim(preg_replace('/\s+/', ' ', $trailer));
        $out[] = $trailer;

        return implode("\n", $out);
    }

    public static function pageCount(string $pdf): ?int
    {
        if (preg_match('/\/Count\s+(\d+)/', $pdf, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /** Decode the /Title Info string (UTF-16BE hex with BOM). */
    public static function infoTitle(string $pdf): ?string
    {
        if (!preg_match('/\/Title\s*<([0-9A-Fa-f]+)>/', $pdf, $m)) {
            return null;
        }
        $bin = hex2bin($m[1]);

        return mb_convert_encoding(substr($bin, 2), 'UTF-8', 'UTF-16BE');
    }
}
