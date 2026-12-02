<?php

declare(strict_types=1);

namespace Folio\Font;

/**
 * One registered font file: family + weight + style + parsed font.
 */
class Face
{
    private static int $nextId = 0;

    public readonly int $id;
    public string $bytes;

    public function __construct(
        public string $family,
        public int $weight,
        public string $style,
        public TTFont $font,
        public ?string $source = null,
    ) {
        $this->id = ++self::$nextId;
        $this->bytes = $font->data;
    }

    public function upm(): int
    {
        return $this->font->unitsPerEm;
    }
}
