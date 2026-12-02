<?php

declare(strict_types=1);

namespace Folio\Font;

use Folio\Util\ByteReader;
use Folio\Util\Fmt;

/**
 * TrueType / OpenType (glyf) font parser: metrics, cmap, kerning (kern + GPOS),
 * outlines, subsetting. OpenType fonts with CFF outlines are parsed for
 * metrics and can be embedded in PDF whole.
 * Port of folio/src/font/ttf.js.
 */
class TTFont
{
    public string $data;
    public ByteReader $v;

    /** @var array<string,array{offset:int,length:int}> */
    public array $tables = [];
    public bool $isCFF = false;

    public int $unitsPerEm;
    /** @var int[] */
    public array $bbox;
    public int $macStyle;
    public int $locaFormat;

    /** @var array<int,string> */
    public array $names = [];
    public string $familyName = 'Unknown';
    public string $fullName = 'Unknown';
    public string $postscriptName = 'Font';

    public int $numHMetrics;
    public int $weightClass = 400;
    public int $capHeight = 0;
    public int $xHeight = 0;
    public int $ascent;
    public int $descent;
    public int $lineGap;
    public float $italicAngle = 0;
    public int $underlinePosition;
    public int $underlineThickness;
    public bool $isItalic = false;
    public bool $isBold = false;

    public int $numGlyphs;

    /** @var array{off:int,format:int,symbol:bool} */
    private array $cmap;
    /** @var array<int,int> */
    private array $cmapCache = [];
    private ?array $kern = null;

    public function __construct(string $data)
    {
        $this->data = $data;
        $this->v = new ByteReader($data);
        $base = 0;
        $tag0 = $this->v->tag(0);
        if ($tag0 === 'ttcf') {
            $base = $this->v->u32(12);
        } elseif ($tag0 === 'wOFF' || $tag0 === 'wOF2') {
            throw new \RuntimeException('WOFF fonts are not supported; supply the .ttf/.otf file');
        }
        $numTables = $this->v->u16($base + 4);
        for ($i = 0; $i < $numTables; $i++) {
            $o = $base + 12 + $i * 16;
            $this->tables[$this->v->tag($o)] = [
                'offset' => $this->v->u32($o + 8),
                'length' => $this->v->u32($o + 12),
            ];
        }
        $this->isCFF = isset($this->tables['CFF ']) && !isset($this->tables['glyf']);
        foreach (['head', 'hhea', 'hmtx', 'maxp', 'cmap'] as $t) {
            if (!isset($this->tables[$t])) {
                throw new \RuntimeException('Font is missing required table: ' . $t);
            }
        }
        $this->parseHead();
        $this->parseNames();
        $this->parseMetrics();
        $this->numGlyphs = $this->v->u16($this->tables['maxp']['offset'] + 4);
        $this->cmap = $this->buildCmap();
    }

    private function parseHead(): void
    {
        $o = $this->tables['head']['offset'];
        $this->unitsPerEm = $this->v->u16($o + 18);
        $this->bbox = [$this->v->i16($o + 36), $this->v->i16($o + 38), $this->v->i16($o + 40), $this->v->i16($o + 42)];
        $this->macStyle = $this->v->u16($o + 44);
        $this->locaFormat = $this->v->i16($o + 50);
    }

    private function parseNames(): void
    {
        $t = $this->tables['name'] ?? null;
        if (!$t) {
            return;
        }
        $count = $this->v->u16($t['offset'] + 2);
        $so = $t['offset'] + $this->v->u16($t['offset'] + 4);
        for ($i = 0; $i < $count; $i++) {
            $r = $t['offset'] + 6 + $i * 12;
            $pid = $this->v->u16($r);
            $id = $this->v->u16($r + 6);
            $len = $this->v->u16($r + 8);
            $off = $this->v->u16($r + 10);
            if (isset($this->names[$id]) && $pid !== 3) {
                continue;
            }
            $s = '';
            $b = $so + $off;
            if ($pid === 3 || $pid === 0) {
                $raw = substr($this->data, $b, $len);
                $s = mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE');
            } else {
                for ($k = 0; $k < $len; $k++) {
                    $s .= chr($this->v->u8($b + $k));
                }
            }
            if ($pid === 3 || !isset($this->names[$id])) {
                $this->names[$id] = $s;
            }
        }
        $this->familyName = $this->names[16] ?? $this->names[1] ?? 'Unknown';
        $this->fullName = $this->names[4] ?? $this->familyName;
        $ps = preg_replace('/[^\x21-\x7e]/', '', $this->names[6] ?? $this->fullName) ?? '';
        $ps = preg_replace('/[\[\](){}<>\/%]/', '', $ps) ?? '';
        $this->postscriptName = $ps !== '' ? $ps : 'Font';
    }

    private function parseMetrics(): void
    {
        $hh = $this->tables['hhea']['offset'];
        $asc = $this->v->i16($hh + 4);
        $desc = $this->v->i16($hh + 6);
        $gap = $this->v->i16($hh + 8);
        $this->numHMetrics = $this->v->u16($hh + 34);
        $this->weightClass = 400;
        $this->capHeight = 0;
        $this->xHeight = 0;
        $italicSel = false;
        $os = $this->tables['OS/2'] ?? null;
        if ($os) {
            $o = $os['offset'];
            $ver = $this->v->u16($o);
            $this->weightClass = $this->v->u16($o + 4);
            $sel = $this->v->u16($o + 62);
            $italicSel = (bool) ($sel & 1);
            if (($sel & 128) || (!$asc && !$desc)) { // USE_TYPO_METRICS or hhea empty
                $ta = $this->v->i16($o + 68);
                $td = $this->v->i16($o + 70);
                $tg = $this->v->i16($o + 72);
                if ($ta || $td) {
                    $asc = $ta;
                    $desc = $td;
                    $gap = $tg;
                }
                if (!$asc && !$desc) {
                    $asc = $this->v->u16($o + 74);
                    $desc = -$this->v->u16($o + 76);
                }
            }
            if ($ver >= 2 && $os['length'] >= 90) {
                $this->xHeight = $this->v->i16($o + 86);
                $this->capHeight = $this->v->i16($o + 88);
            }
        }
        $this->ascent = $asc;
        $this->descent = abs($desc);
        $this->lineGap = $gap;
        if (!$this->capHeight) {
            $this->capHeight = (int) round($asc * 0.7);
        }
        if (!$this->xHeight) {
            $this->xHeight = (int) round($asc * 0.5);
        }
        $this->italicAngle = 0;
        $this->underlinePosition = (int) (-$this->unitsPerEm * 0.1);
        $this->underlineThickness = (int) ($this->unitsPerEm * 0.05);
        $post = $this->tables['post'] ?? null;
        if ($post) {
            $this->italicAngle = $this->v->i16($post['offset'] + 4) + $this->v->u16($post['offset'] + 6) / 65536;
            $this->underlinePosition = $this->v->i16($post['offset'] + 8);
            $ut = $this->v->i16($post['offset'] + 10);
            $this->underlineThickness = $ut ?: $this->underlineThickness;
        }
        $this->isItalic = $italicSel || (bool) ($this->macStyle & 2) || $this->italicAngle != 0;
        $this->isBold = $this->weightClass >= 600 || (bool) ($this->macStyle & 1);
    }

    // ---- cmap ----------------------------------------------------------------------------------

    /** @return array{off:int,format:int,symbol:bool} */
    private function buildCmap(): array
    {
        $t = $this->tables['cmap']['offset'];
        $n = $this->v->u16($t + 2);
        $best = null;
        $bestScore = -1;
        for ($i = 0; $i < $n; $i++) {
            $pid = $this->v->u16($t + 4 + $i * 8);
            $eid = $this->v->u16($t + 6 + $i * 8);
            $off = $t + $this->v->u32($t + 8 + $i * 8);
            $format = $this->v->u16($off);
            $score = -1;
            if ($pid === 3 && $eid === 10 && $format === 12) {
                $score = 6;
            } elseif ($pid === 0 && $format === 12) {
                $score = 5;
            } elseif ($pid === 3 && $eid === 1 && $format === 4) {
                $score = 4;
            } elseif ($pid === 0 && $format === 4) {
                $score = 3;
            } elseif ($pid === 3 && $eid === 0) {
                $score = 2;
            } elseif ($pid === 1 && $eid === 0) {
                $score = 1;
            }
            if ($score > $bestScore && in_array($format, [0, 4, 6, 12], true)) {
                $best = ['off' => $off, 'format' => $format, 'symbol' => $pid === 3 && $eid === 0];
                $bestScore = $score;
            }
        }
        if (!$best) {
            throw new \RuntimeException('Font has no usable cmap subtable');
        }

        return $best;
    }

    private function lookup(int $cp): int
    {
        $off = $this->cmap['off'];
        $format = $this->cmap['format'];
        if ($format === 12) {
            $lo = 0;
            $hi = $this->v->u32($off + 12) - 1;
            while ($lo <= $hi) {
                $mid = ($lo + $hi) >> 1;
                $g = $off + 16 + $mid * 12;
                $s = $this->v->u32($g);
                $e = $this->v->u32($g + 4);
                if ($cp < $s) {
                    $hi = $mid - 1;
                } elseif ($cp > $e) {
                    $lo = $mid + 1;
                } else {
                    return $this->v->u32($g + 8) + ($cp - $s);
                }
            }

            return 0;
        }
        if ($format === 4) {
            if ($cp > 0xFFFF) {
                return 0;
            }
            $segX2 = $this->v->u16($off + 6);
            $segs = intdiv($segX2, 2);
            $endO = $off + 14;
            $startO = $endO + $segX2 + 2;
            $deltaO = $startO + $segX2;
            $rangeO = $deltaO + $segX2;
            $lo = 0;
            $hi = $segs - 1;
            while ($lo <= $hi) {
                $mid = ($lo + $hi) >> 1;
                $e = $this->v->u16($endO + $mid * 2);
                if ($cp > $e) {
                    $lo = $mid + 1;
                } else {
                    $s = $this->v->u16($startO + $mid * 2);
                    if ($cp < $s) {
                        $hi = $mid - 1;
                    } else {
                        $delta = $this->v->i16($deltaO + $mid * 2);
                        $ro = $this->v->u16($rangeO + $mid * 2);
                        if (!$ro) {
                            return ($cp + $delta) & 0xFFFF;
                        }
                        $g = $this->v->u16($rangeO + $mid * 2 + $ro + ($cp - $s) * 2);

                        return $g ? ($g + $delta) & 0xFFFF : 0;
                    }
                }
            }

            return 0;
        }
        if ($format === 0) {
            return $cp < 256 ? $this->v->u8($off + 6 + $cp) : 0;
        }
        if ($format === 6) {
            $first = $this->v->u16($off + 6);
            $cnt = $this->v->u16($off + 8);

            return ($cp >= $first && $cp < $first + $cnt) ? $this->v->u16($off + 10 + ($cp - $first) * 2) : 0;
        }

        return 0;
    }

    /** Glyph id for a code point (0 = .notdef). */
    public function glyphIndex(int $cp): int
    {
        $g = $this->cmapCache[$cp] ?? null;
        if ($g === null) {
            $g = $this->lookup($cp);
            if (!$g && $this->cmap['symbol']) {
                $g = $this->lookup(0xF000 + $cp);
            }
            $this->cmapCache[$cp] = $g;
        }

        return $g;
    }

    public function has(int $cp): bool
    {
        return $this->glyphIndex($cp) !== 0;
    }

    // ---- metrics -------------------------------------------------------------------------------

    public function advance(int $gid): int
    {
        $t = $this->tables['hmtx']['offset'];

        return $this->v->u16($t + 4 * ($gid < $this->numHMetrics ? $gid : $this->numHMetrics - 1));
    }

    public function lsb(int $gid): int
    {
        $t = $this->tables['hmtx']['offset'];

        return $gid < $this->numHMetrics
            ? $this->v->i16($t + 4 * $gid + 2)
            : $this->v->i16($t + 4 * $this->numHMetrics + 2 * ($gid - $this->numHMetrics));
    }

    // ---- kerning -------------------------------------------------------------------------------

    /** Kerning adjustment (font units, usually negative) between two glyphs. */
    public function kerning(int $l, int $r): int
    {
        if ($this->kern === null) {
            $this->kern = $this->parseKerning();
        }
        $key = $l * 65536 + $r;
        if (array_key_exists($key, $this->kern['cache'])) {
            return $this->kern['cache'][$key];
        }
        $v = $this->kern['pairs'][$key] ?? 0;
        foreach ($this->kern['gpos'] as $lookup) {
            foreach ($lookup as $st) {
                $val = $st($l, $r);
                if ($val !== null) {
                    $v += $val;
                    break;
                }
            }
        }
        $this->kern['cache'][$key] = $v;

        return $v;
    }

    private function parseKerning(): array
    {
        $pairs = [];
        $gpos = [];
        $k = $this->tables['kern'] ?? null;
        if ($k) {
            try {
                $o = $k['offset'];
                if ($this->v->u16($o) === 0) {
                    $n = $this->v->u16($o + 2);
                    $o += 4;
                    for ($i = 0; $i < $n; $i++) {
                        $len = $this->v->u16($o + 2);
                        $cov = $this->v->u16($o + 4);
                        if (($cov >> 8) === 0 && ($cov & 1)) {
                            $np = $this->v->u16($o + 6);
                            for ($p = 0; $p < $np; $p++) {
                                $q = $o + 14 + $p * 6;
                                $pairs[$this->v->u16($q) * 65536 + $this->v->u16($q + 2)] = $this->v->i16($q + 4);
                            }
                        }
                        $o += $len;
                    }
                }
            } catch (\Throwable) {
                // ignore malformed kern
            }
        }
        if (isset($this->tables['GPOS'])) {
            try {
                $this->parseGPOS($gpos);
            } catch (\Throwable) {
                // ignore malformed GPOS
            }
        }

        return ['pairs' => $pairs, 'gpos' => $gpos, 'cache' => []];
    }

    /** @return array<int,int> glyph -> index */
    private function coverage(int $o): array
    {
        $m = [];
        $f = $this->v->u16($o);
        if ($f === 1) {
            $n = $this->v->u16($o + 2);
            for ($i = 0; $i < $n; $i++) {
                $m[$this->v->u16($o + 4 + $i * 2)] = $i;
            }
        } else {
            $n = $this->v->u16($o + 2);
            for ($i = 0; $i < $n; $i++) {
                $r = $o + 4 + $i * 6;
                $s = $this->v->u16($r);
                $e = $this->v->u16($r + 2);
                $c = $this->v->u16($r + 4);
                for ($g = $s; $g <= $e; $g++) {
                    $m[$g] = $c + $g - $s;
                }
            }
        }

        return $m;
    }

    /** @return array<int,int> glyph -> class */
    private function classDef(int $o): array
    {
        $m = [];
        $f = $this->v->u16($o);
        if ($f === 1) {
            $s = $this->v->u16($o + 2);
            $n = $this->v->u16($o + 4);
            for ($i = 0; $i < $n; $i++) {
                $m[$s + $i] = $this->v->u16($o + 6 + $i * 2);
            }
        } else {
            $n = $this->v->u16($o + 2);
            for ($i = 0; $i < $n; $i++) {
                $r = $o + 4 + $i * 6;
                $s = $this->v->u16($r);
                $e = $this->v->u16($r + 2);
                $c = $this->v->u16($r + 4);
                for ($g = $s; $g <= $e; $g++) {
                    $m[$g] = $c;
                }
            }
        }

        return $m;
    }

    private function parseGPOS(array &$out): void
    {
        $g = $this->tables['GPOS']['offset'];
        $fl = $g + $this->v->u16($g + 6);
        $ll = $g + $this->v->u16($g + 8);
        $want = [];
        $nf = $this->v->u16($fl);
        for ($i = 0; $i < $nf; $i++) {
            if ($this->v->tag($fl + 2 + $i * 6) !== 'kern') {
                continue;
            }
            $f = $fl + $this->v->u16($fl + 6 + $i * 6);
            $nl = $this->v->u16($f + 2);
            for ($j = 0; $j < $nl; $j++) {
                $want[$this->v->u16($f + 4 + $j * 2)] = true;
            }
        }
        $nLookups = $this->v->u16($ll);
        foreach (array_keys($want) as $li) {
            if ($li >= $nLookups) {
                continue;
            }
            $lo = $ll + $this->v->u16($ll + 2 + $li * 2);
            $type = $this->v->u16($lo);
            $ns = $this->v->u16($lo + 4);
            $subs = [];
            for ($s = 0; $s < $ns; $s++) {
                $so = $lo + $this->v->u16($lo + 6 + $s * 2);
                $t = $type;
                if ($type === 9) {
                    $t = $this->v->u16($so + 2);
                    $so = $so + $this->v->u32($so + 4);
                }
                if ($t === 2) {
                    $subs[] = $this->pairPos($so);
                }
            }
            if (count($subs)) {
                $out[] = $subs;
            }
        }
    }

    /** @return callable(int,int):?int */
    private function pairPos(int $o): callable
    {
        $fmt1 = $this->v->u16($o);
        $cov = $this->coverage($o + $this->v->u16($o + 2));
        $vf1 = $this->v->u16($o + 4);
        $vf2 = $this->v->u16($o + 6);
        $size = function ($f) {
            $n = 0;
            for ($b = 0; $b < 8; $b++) {
                if ($f & (1 << $b)) {
                    $n++;
                }
            }

            return $n * 2;
        };
        $s1 = $size($vf1);
        $s2 = $size($vf2);
        $xAdvIdx = ($vf1 & 4) ? ((($vf1 & 1) ? 1 : 0) + (($vf1 & 2) ? 1 : 0)) * 2 : -1;
        $v = $this->v;
        $val = function ($p) use ($v, $xAdvIdx) {
            return $xAdvIdx < 0 ? 0 : $v->i16($p + $xAdvIdx);
        };
        if ($fmt1 === 1) {
            $n = $this->v->u16($o + 8);
            $offs = [];
            for ($i = 0; $i < $n; $i++) {
                $offs[] = $o + $this->v->u16($o + 10 + $i * 2);
            }

            return function ($l, $r) use ($cov, $offs, $v, $s1, $s2, $val) {
                $ci = $cov[$l] ?? null;
                if ($ci === null) {
                    return null;
                }
                $ps = $offs[$ci];
                $cnt = $v->u16($ps);
                $rec = 2 + $s1 + $s2;
                $lo = 0;
                $hi = $cnt - 1;
                while ($lo <= $hi) {
                    $mid = ($lo + $hi) >> 1;
                    $p = $ps + 2 + $mid * $rec;
                    $sg = $v->u16($p);
                    if ($sg === $r) {
                        return $val($p + 2);
                    }
                    if ($sg < $r) {
                        $lo = $mid + 1;
                    } else {
                        $hi = $mid - 1;
                    }
                }

                return null;
            };
        }
        $cd1 = $this->classDef($o + $this->v->u16($o + 8));
        $cd2 = $this->classDef($o + $this->v->u16($o + 10));
        $c1n = $this->v->u16($o + 12);
        $c2n = $this->v->u16($o + 14);
        $rec = $s1 + $s2;

        return function ($l, $r) use ($cov, $cd1, $cd2, $c1n, $c2n, $rec, $val, $o) {
            if (!isset($cov[$l])) {
                return null;
            }
            $c1 = $cd1[$l] ?? 0;
            $c2 = $cd2[$r] ?? 0;
            if ($c1 >= $c1n || $c2 >= $c2n) {
                return null;
            }

            return $val($o + 16 + ($c1 * $c2n + $c2) * $rec);
        };
    }

    // ---- outlines --------------------------------------------------------------------------------

    /** @return array{int,int}|null byte range of the glyph in glyf */
    private function glyphRange(int $gid): ?array
    {
        $loca = $this->tables['loca']['offset'];
        $g = $this->tables['glyf'];
        if ($this->locaFormat === 0) {
            $a = $this->v->u16($loca + $gid * 2) * 2;
            $b = $this->v->u16($loca + $gid * 2 + 2) * 2;
        } else {
            $a = $this->v->u32($loca + $gid * 4);
            $b = $this->v->u32($loca + $gid * 4 + 4);
        }

        return $b > $a ? [$g['offset'] + $a, $g['offset'] + $b] : null;
    }

    /**
     * Contours of a glyph in font units (y up): array of arrays of [x,y,on].
     *
     * @return array<int,array<int,array{int,int,bool}>>
     */
    public function contours(int $gid, int $depth = 0): array
    {
        if ($this->isCFF) {
            throw new \RuntimeException('Outlines of CFF-based OpenType fonts are not supported (use textMode "text" or a TrueType font)');
        }
        if ($gid >= $this->numGlyphs || $depth > 6) {
            return [];
        }
        $r = $this->glyphRange($gid);
        if (!$r) {
            return [];
        }
        $o = $r[0];
        $nc = $this->v->i16($o);
        $o += 10;
        if ($nc >= 0) {
            $ends = [];
            for ($i = 0; $i < $nc; $i++) {
                $ends[] = $this->v->u16($o);
                $o += 2;
            }
            $np = $nc ? $ends[$nc - 1] + 1 : 0;
            $o += 2 + $this->v->u16($o);
            $flags = [];
            while (count($flags) < $np) {
                $f = $this->v->u8($o++);
                $flags[] = $f;
                if ($f & 8) {
                    $rep = $this->v->u8($o++);
                    while ($rep--) {
                        $flags[] = $f;
                    }
                }
            }
            $xs = array_fill(0, $np, 0);
            $ys = array_fill(0, $np, 0);
            $vv = 0;
            for ($i = 0; $i < $np; $i++) {
                $f = $flags[$i];
                if ($f & 2) {
                    $d = $this->v->u8($o++);
                    $vv += ($f & 16) ? $d : -$d;
                } elseif (!($f & 16)) {
                    $vv += $this->v->i16($o);
                    $o += 2;
                }
                $xs[$i] = $vv;
            }
            $vv = 0;
            for ($i = 0; $i < $np; $i++) {
                $f = $flags[$i];
                if ($f & 4) {
                    $d = $this->v->u8($o++);
                    $vv += ($f & 32) ? $d : -$d;
                } elseif (!($f & 32)) {
                    $vv += $this->v->i16($o);
                    $o += 2;
                }
                $ys[$i] = $vv;
            }
            $out = [];
            $s = 0;
            foreach ($ends as $e) {
                $c = [];
                for ($i = $s; $i <= $e; $i++) {
                    $c[] = [$xs[$i], $ys[$i], (bool) ($flags[$i] & 1)];
                }
                $out[] = $c;
                $s = $e + 1;
            }

            return $out;
        }
        $out = [];
        for (;;) {
            $fl = $this->v->u16($o);
            $gi = $this->v->u16($o + 2);
            $o += 4;
            if ($fl & 1) {
                $dx = $this->v->i16($o);
                $dy = $this->v->i16($o + 2);
                $o += 4;
            } else {
                $dx = $this->v->i8($o);
                $dy = $this->v->i8($o + 1);
                $o += 2;
            }
            if (!($fl & 2)) {
                $dx = 0;
                $dy = 0;
            }
            $a = 1;
            $b = 0;
            $c = 0;
            $d = 1;
            $v = $this->v;
            $f2 = function ($p) use ($v) {
                return $v->i16($p) / 16384;
            };
            if ($fl & 8) {
                $a = $d = $f2($o);
                $o += 2;
            } elseif ($fl & 0x40) {
                $a = $f2($o);
                $d = $f2($o + 2);
                $o += 4;
            } elseif ($fl & 0x80) {
                $a = $f2($o);
                $b = $f2($o + 2);
                $c = $f2($o + 4);
                $d = $f2($o + 6);
                $o += 8;
            }
            foreach ($this->contours($gi, $depth + 1) as $ct) {
                $mapped = [];
                foreach ($ct as $p) {
                    $mapped[] = [$a * $p[0] + $c * $p[1] + $dx, $b * $p[0] + $d * $p[1] + $dy, $p[2]];
                }
                $out[] = $mapped;
            }
            if (!($fl & 0x20)) {
                break;
            }
        }

        return $out;
    }

    /**
     * SVG path data for a glyph. (x0,y0)=baseline origin, size in user units;
     * y axis flipped to SVG.
     */
    public function glyphPath(int $gid, float $size, float $x0 = 0, float $y0 = 0): string
    {
        $k = $size / $this->unitsPerEm;
        $X = fn ($p) => Fmt::fmt2($x0 + $p[0] * $k);
        $Y = fn ($p) => Fmt::fmt2($y0 - $p[1] * $k);
        $d = '';
        foreach ($this->contours($gid) as $pts) {
            $n = count($pts);
            if ($n < 2) {
                continue;
            }
            if ($pts[0][2]) {
                $start = $pts[0];
                $seq = array_slice($pts, 1);
            } elseif ($pts[$n - 1][2]) {
                $start = $pts[$n - 1];
                $seq = array_slice($pts, 0, $n - 1);
            } else {
                $start = [($pts[0][0] + $pts[$n - 1][0]) / 2, ($pts[0][1] + $pts[$n - 1][1]) / 2, true];
                $seq = $pts;
            }
            $d .= 'M' . $X($start) . ' ' . $Y($start);
            $ctrl = null;
            foreach ($seq as $p) {
                if ($p[2]) {
                    $d .= $ctrl
                        ? 'Q' . $X($ctrl) . ' ' . $Y($ctrl) . ' ' . $X($p) . ' ' . $Y($p)
                        : 'L' . $X($p) . ' ' . $Y($p);
                    $ctrl = null;
                } else {
                    if ($ctrl) {
                        $m = [($ctrl[0] + $p[0]) / 2, ($ctrl[1] + $p[1]) / 2];
                        $d .= 'Q' . $X($ctrl) . ' ' . $Y($ctrl) . ' ' . $X($m) . ' ' . $Y($m);
                    }
                    $ctrl = $p;
                }
            }
            if ($ctrl) {
                $d .= 'Q' . $X($ctrl) . ' ' . $Y($ctrl) . ' ' . $X($start) . ' ' . $Y($start);
            }
            $d .= 'Z';
        }

        return $d;
    }

    // ---- subsetting (TrueType only) --------------------------------------------------------------

    /**
     * Build a minimal TrueType font containing only `gids` (glyph ids preserved).
     *
     * @param int[] $gids
     */
    public function subset(array $gids): string
    {
        if ($this->isCFF) {
            throw new \RuntimeException('Cannot subset CFF fonts');
        }
        $used = [0 => true];
        $todo = $gids;
        while (count($todo)) {
            $g = array_pop($todo);
            if (isset($used[$g]) || $g >= $this->numGlyphs) {
                continue;
            }
            $used[$g] = true;
            $r = $this->glyphRange($g);
            if ($r && $this->v->i16($r[0]) < 0) {
                $o = $r[0] + 10;
                for (;;) {
                    $fl = $this->v->u16($o);
                    $todo[] = $this->v->u16($o + 2);
                    $o += 4;
                    $o += ($fl & 1) ? 4 : 2;
                    $o += ($fl & 8) ? 2 : (($fl & 0x40) ? 4 : (($fl & 0x80) ? 8 : 0));
                    if (!($fl & 0x20)) {
                        break;
                    }
                }
            }
        }
        $maxG = max(array_keys($used));
        $n = $maxG + 1;
        $glyfParts = [];
        $loca = array_fill(0, $n + 1, 0);
        $off = 0;
        for ($g = 0; $g < $n; $g++) {
            $loca[$g] = $off;
            $r = isset($used[$g]) ? $this->glyphRange($g) : null;
            if ($r) {
                $len = $r[1] - $r[0];
                $padded = ($len + 3) & ~3;
                $chunk = substr($this->data, $r[0], $len) . str_repeat("\x00", $padded - $len);
                $glyfParts[] = $chunk;
                $off += $padded;
            }
        }
        $loca[$n] = $off;
        $be32 = function (array $arr): string {
            $out = '';
            foreach ($arr as $x) {
                $out .= pack('N', $x);
            }

            return $out;
        };
        $hmtx = '';
        for ($g = 0; $g < $n; $g++) {
            $hmtx .= pack('n', $this->advance($g)) . pack('n', $this->lsb($g) & 0xFFFF);
        }
        $copy = function (string $tag): ?string {
            $t = $this->tables[$tag] ?? null;

            return $t ? substr($this->data, $t['offset'], $t['length']) : null;
        };
        $head = $copy('head');
        $head[50] = "\x00";
        $head[51] = "\x01"; // locaFormat = 1
        $head[8] = $head[9] = $head[10] = $head[11] = "\x00"; // checkSumAdjustment = 0
        $hhea = $copy('hhea');
        $hhea = substr_replace($hhea, pack('n', $n), 34, 2);
        $maxp = $copy('maxp');
        $maxp = substr_replace($maxp, pack('n', $n), 4, 2);
        $tabs = [
            'glyf' => implode('', $glyfParts),
            'head' => $head, 'hhea' => $hhea, 'hmtx' => $hmtx,
            'loca' => $be32($loca), 'maxp' => $maxp,
        ];
        foreach (['cvt ', 'fpgm', 'prep'] as $t) {
            $c = $copy($t);
            if ($c !== null) {
                $tabs[$t] = $c;
            }
        }

        return self::buildSfnt($tabs);
    }

    private static function checksum(string $u8): int
    {
        $s = 0;
        $len = strlen($u8);
        $n = $len & ~3;
        for ($i = 0; $i < $n; $i += 4) {
            $s = ($s + ((ord($u8[$i]) << 24) | (ord($u8[$i + 1]) << 16) | (ord($u8[$i + 2]) << 8) | ord($u8[$i + 3]))) & 0xFFFFFFFF;
        }
        if ($len & 3) {
            $w = 0;
            for ($i = $n; $i < $n + 4; $i++) {
                $w = (($w << 8) | (ord($u8[$i] ?? "\x00"))) & 0xFFFFFFFF;
            }
            $s = ($s + $w) & 0xFFFFFFFF;
        }

        return $s;
    }

    /** @param array<string,string> $tabs */
    private static function buildSfnt(array $tabs): string
    {
        $tags = array_keys($tabs);
        sort($tags);
        $nt = count($tags);
        $sr = 1;
        $es = 0;
        while ($sr * 2 <= $nt) {
            $sr *= 2;
            $es++;
        }
        $pos = 12 + $nt * 16;
        $padded = [];
        foreach ($tags as $t) {
            $d = $tabs[$t];
            $padded[] = $d . str_repeat("\x00", ((strlen($d) + 3) & ~3) - strlen($d));
        }
        $total = $pos + array_sum(array_map('strlen', $padded));
        $out = str_repeat("\x00", $total);
        $out = substr_replace($out, pack('N', 0x00010000), 0, 4);
        $out = substr_replace($out, pack('n', $nt), 4, 2);
        $out = substr_replace($out, pack('n', $sr * 16), 6, 2);
        $out = substr_replace($out, pack('n', $es), 8, 2);
        $out = substr_replace($out, pack('n', $nt * 16 - $sr * 16), 10, 2);
        $headOff = 0;
        foreach ($tags as $i => $t) {
            $o = 12 + $i * 16;
            $out = substr_replace($out, $t, $o, 4);
            $out = substr_replace($out, pack('N', self::checksum($padded[$i])), $o + 4, 4);
            $out = substr_replace($out, pack('N', $pos), $o + 8, 4);
            $out = substr_replace($out, pack('N', strlen($tabs[$t])), $o + 12, 4);
            $out = substr_replace($out, $padded[$i], $pos, strlen($padded[$i]));
            if ($t === 'head') {
                $headOff = $pos;
            }
            $pos += strlen($padded[$i]);
        }
        $out = substr_replace($out, pack('N', (0xB1B0AFBA - self::checksum($out)) & 0xFFFFFFFF), $headOff + 8, 4);

        return $out;
    }
}
