<?php

declare(strict_types=1);

namespace Folio\Font;

use Folio\Util\Chars;

/**
 * Font registry: family/weight/style matching, glyph lookup and measurement.
 * Port of folio/src/font/registry.js.
 */
class Registry
{
    /** @var Face[] */
    public array $faces = [];

    /** @var array<string,string> generic -> family */
    public array $generics = [];

    /** @var array<string,Face[]> */
    private array $cache = [];

    /**
     * What happens when a requested family is not registered at all:
     * 'warn' (default for the registry itself) falls back to a registered
     * font and records a warning; 'error' throws. Folio sets this from
     * the document options (`missingFont`, see DocOptions); the strict
     * preset uses 'error'.
     */
    public string $missingFont = 'warn';

    /** @var string[] Warnings recorded by resolve() in 'warn' mode. */
    public array $warnings = [];

    /**
     * Register a font file.
     *
     * @param string $family Family name to register under
     * @param string $source File path or raw font bytes
     * @param array{weight?:int,style?:string} $opts
     */
    public function add(string $family, string $source, array $opts = []): Face
    {
        $bytes = $this->loadBytes($source);
        $font = new TTFont($bytes);
        $face = new Face(
            $family,
            $opts['weight'] ?? $font->weightClass,
            $opts['style'] ?? ($font->isItalic ? 'italic' : 'normal'),
            $font,
            $this->isPath($source) ? $source : null,
        );
        $this->faces[] = $face;
        $this->cache = [];

        return $face;
    }

    private function isPath(string $source): bool
    {
        // The JS engine distinguishes paths from bytes by type; in PHP both
        // are strings. Real font files always contain NUL bytes in the
        // header, so short NUL-free text is treated as a file path.
        if (str_contains($source, "\x00")) {
            return false;
        }

        return strlen($source) <= 1024;
    }

    private function loadBytes(string $source): string
    {
        if ($this->isPath($source)) {
            $b = @file_get_contents($source);
            if ($b === false) {
                throw new \RuntimeException('Cannot read font file "' . $source . '"');
            }

            return $b;
        }

        return $source;
    }

    /**
     * Map a generic CSS family (serif, sans-serif, monospace, cursive, ...) to a registered family.
     */
    public function alias(string $generic, string $family): void
    {
        $this->generics[strtolower($generic)] = $family;
        $this->cache = [];
    }

    /** @return string[] */
    public function families(): array
    {
        return array_values(array_unique(array_map(fn ($f) => $f->family, $this->faces)));
    }

    /** @return Face[] */
    private function inFamily(string $name): array
    {
        $name = strtolower($name);
        $g = $this->generics[$name] ?? null;
        if ($g !== null) {
            $name = strtolower($g);
        }

        return array_values(array_filter($this->faces, fn ($f) => strtolower($f->family) === $name));
    }

    /** @param Face[] $cands */
    private function best(array $cands, int $weight, string $style): Face
    {
        $wantItalic = $style === 'italic' || $style === 'oblique';
        $pool = array_values(array_filter($cands, fn ($f) => ($f->style !== 'normal') === $wantItalic));
        if (count($pool) === 0) {
            $pool = $cands;
        }
        $best = null;
        $bd = 1e9;
        foreach ($pool as $f) {
            $d = abs($f->weight - $weight) + ($f->weight < $weight ? 0.1 : 0); // ties go to the heavier face
            if ($d < $bd) {
                $bd = $d;
                $best = $f;
            }
        }

        return $best;
    }

    /**
     * Pick the face for a CSS font-family list, weight and style.
     * If `text` is given the first face covering it wins.
     *
     * @param array<string,mixed>|string $familyList
     */
    public function resolve(mixed $familyList, int $weight = 400, string $style = 'normal', ?string $text = null): Face
    {
        if (count($this->faces) === 0) {
            throw new \RuntimeException('No fonts registered. Call $doc->addFont($family, $path) or $doc->useDefaultFonts() first.');
        }
        $key = (string) $familyList . '|' . $weight . '|' . $style;
        $cands = $this->cache[$key] ?? null;
        if ($cands === null) {
            $cands = [];
            $matched = false;
            foreach (self::parseFamilyList((string) $familyList) as $n) {
                $fs = $this->inFamily($n);
                if (count($fs)) {
                    $matched = true;
                    $b = $this->best($fs, $weight, $style);
                    if (!in_array($b, $cands, true)) {
                        $cands[] = $b;
                    }
                }
            }
            if (!$matched) {
                if ($this->missingFont === 'error') {
                    throw new \RuntimeException('Folio missing font: family "' . (string) $familyList . '" (weight ' . $weight . ', style ' . $style . ') is not registered');
                }
                $this->warnings[] = 'Folio missing font warning: family "' . (string) $familyList . '" is not registered; fell back to a registered font';
            }
            if (count($cands) === 0) {
                $fb = $this->inFamily('sans-serif');
                $cands[] = count($fb)
                    ? $this->best($fb, $weight, $style)
                    : $this->best($this->inFamily($this->faces[0]->family), $weight, $style);
            }
            $this->cache[$key] = $cands;
        }
        if ($text !== null && count($cands) > 1) {
            foreach ($cands as $f) {
                $ok = true;
                foreach (Chars::codepoints($text) as $cp) {
                    if ($cp > 32 && $cp !== 160 && !$f->font->has($cp)) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    return $f;
                }
            }
        }

        return $cands[0];
    }

    /** @return string[] */
    public static function parseFamilyList(string $s): array
    {
        $out = [];
        if (!preg_match_all('/\s*(?:"([^"]+)"|\'([^\']+)\'|([^,]+))\s*(?:,|$)/', $s, $mm, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($mm as $m) {
            $v = trim($m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')));
            if ($v !== '') {
                $out[] = $v;
            }
        }

        return $out;
    }

    /**
     * Glyph ids for a string.
     *
     * @return int[]
     */
    public function glyphs(Face $face, string $text): array
    {
        $out = [];
        foreach (Chars::codepoints($text) as $cp) {
            $out[] = $face->font->glyphIndex(self::normalizeCp($cp));
        }

        return $out;
    }

    /**
     * Text advance width in user units.
     */
    public function width(
        Face $face,
        string $text,
        float $size,
        float $letterSpacing = 0,
        float $wordSpacing = 0,
        bool $kerning = true,
    ): float {
        $f = $face->font;
        $w = 0;
        $prev = -1;
        $n = 0;
        $spaces = 0;
        foreach (Chars::codepoints($text) as $cp) {
            $cp = self::normalizeCp($cp);
            $g = $f->glyphIndex($cp);
            $w += $f->advance($g);
            if ($kerning && $prev >= 0) {
                $w += $f->kerning($prev, $g);
            }
            $prev = $g;
            $n++;
            if ($cp === 32 || $cp === 160) {
                $spaces++;
            }
        }

        return $w * $size / $f->unitsPerEm + $letterSpacing * $n + $wordSpacing * $spaces;
    }

    /**
     * Treat exotic spaces/control chars as plain space so they never render as notdef boxes.
     */
    public static function normalizeCp(int $cp): int
    {
        if ($cp === 9 || $cp === 0x2009 || $cp === 0x2002 || $cp === 0x2003
            || $cp === 0x202F || $cp === 0x200A || $cp === 0x2005) {
            return 32;
        }

        return $cp;
    }
}
