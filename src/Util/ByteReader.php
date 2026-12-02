<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * Big-endian binary reader over a PHP string (mirrors DataView usage).
 */
final class ByteReader
{
    public readonly string $data;
    public readonly int $length;

    public function __construct(string $data)
    {
        $this->data = $data;
        $this->length = strlen($data);
    }

    public function u8(int $o): int
    {
        return ord($this->data[$o]);
    }

    public function i8(int $o): int
    {
        $v = ord($this->data[$o]);

        return $v >= 0x80 ? $v - 0x100 : $v;
    }

    public function u16(int $o): int
    {
        return (ord($this->data[$o]) << 8) | ord($this->data[$o + 1]);
    }

    public function i16(int $o): int
    {
        $v = $this->u16($o);

        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    public function u32(int $o): int
    {
        return ((ord($this->data[$o]) << 24) | (ord($this->data[$o + 1]) << 16)
            | (ord($this->data[$o + 2]) << 8) | ord($this->data[$o + 3]));
    }

    public function tag(int $o): string
    {
        return substr($this->data, $o, 4);
    }

    public function bytes(int $o, int $len): string
    {
        return substr($this->data, $o, $len);
    }
}
