<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * zlib deflate/inflate (zlib/RFC1950 format, like the JS engine's Node path).
 */
final class Zlib
{
    public static function deflate(string $data): string
    {
        $out = gzcompress($data, 9);
        if ($out === false) {
            throw new \RuntimeException('zlib deflate failed');
        }

        return $out;
    }

    public static function inflate(string $data): string
    {
        $out = @gzuncompress($data);
        if ($out === false) {
            // Fall back to raw inflate (skip the 2-byte zlib header).
            $out = @gzinflate(substr($data, 2));
        }
        if ($out === false) {
            throw new \RuntimeException('zlib inflate failed: corrupt data');
        }

        return $out;
    }
}
