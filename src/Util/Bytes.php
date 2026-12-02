<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * Byte helpers. In PHP, binary data is just a string, so most of these
 * are thin wrappers kept for API parity with the JS engine.
 */
final class Bytes
{
    public static function toBase64(string $bytes): string
    {
        return base64_encode($bytes);
    }

    public static function fromBase64(string $str): string
    {
        // Mirror the JS decoder: ignore anything outside the alphabet.
        $clean = preg_replace('/[^A-Za-z0-9+\/=]/', '', $str) ?? '';

        return base64_decode($clean) ?: '';
    }

    public static function concat(array $parts): string
    {
        return implode('', $parts);
    }

    /**
     * Mirror of JS latin1(): low byte of every UTF-16 code unit.
     * All engine call sites pass ASCII, where this is the identity.
     */
    public static function latin1(string $s): string
    {
        if ($s === '' || !preg_match('/[\x80-\xFF]/', $s)) {
            return $s;
        }
        $out = '';
        foreach (Chars::codepoints($s) as $cp) {
            // Split astral code points into UTF-16 surrogates first so the
            // low-byte mapping matches JS charCodeAt() semantics.
            if ($cp > 0xFFFF) {
                $cp -= 0x10000;
                $out .= chr(((0xD800 + ($cp >> 10)) & 0xFF)) . chr(((0xDC00 + ($cp & 0x3FF)) & 0xFF));
            } else {
                $out .= chr($cp & 0xFF);
            }
        }

        return $out;
    }

    public static function hex(string $bytes): string
    {
        return bin2hex($bytes);
    }

    /**
     * Tiny FNV-1a hash of a string or bytes (used to de-duplicate images).
     * Bit-identical to the JS implementation.
     */
    public static function hash(string $x): string
    {
        $h = 0x811C9DC5;
        $n = strlen($x);
        for ($i = 0; $i < $n; $i++) {
            $h ^= ord($x[$i]);
            $h = ($h * 0x01000193) & 0xFFFFFFFF;
        }

        return dechex($h) . ':' . $n;
    }
}
