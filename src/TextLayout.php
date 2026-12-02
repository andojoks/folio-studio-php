<?php

declare(strict_types=1);

namespace Folio;

use Folio\Font\Registry;
use Folio\Font\Face;
use Folio\Util\Chars;

/**
 * Text layout: turns <text> elements (with optional SVG2 inline-size wrapping,
 * text-align, line-height, tspans, dominant-baseline) into explicitly
 * positioned runs. Port of folio/src/layout.js.
 */
class TextLayout
{
    private const CJK = '/[\x{2E80}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}\x{20000}-\x{2FFFF}]/u';

    /** @var array<string,true> */
    private static array $hyph = [];

    private int $sidCounter = 0;

    public function __construct(public Registry $fonts, public bool $kerning = true)
    {
        if (self::$hyph === []) {
            self::$hyph = ["-" => true, "\u{2010}" => true, "\u{2013}" => true, "\u{2014}" => true];
        }
    }

    /** @param array<string,mixed> $style */
    public function face(array $style, ?string $text = null): Face
    {
        return $this->fonts->resolve($style['font-family'], (int) $style['font-weight'], $style['font-style'], $text);
    }

    /** @param array<string,mixed> $style */
    public function width(string $text, array $style): float
    {
        $face = $this->face($style, $text);

        return $this->fonts->width(
            $face,
            $text,
            (float) $style['font-size'],
            (float) $style['letter-spacing'],
            (float) $style['word-spacing'],
            $this->kerning,
        );
    }

    /**
     * Vertical metrics in user units: ascent, descent, line height and half-leading boxes.
     *
     * @param array<string,mixed> $style
     * @return array{asc:float,desc:float,lh:float,above:float,below:float,xh:float,cap:float}
     */
    public function metrics(array $style): array
    {
        $f = $this->face($style)->font;
        $fs = (float) $style['font-size'];
        $k = $fs / $f->unitsPerEm;
        $asc = $f->ascent * $k;
        $desc = $f->descent * $k;
        $lhs = $style['line-height'];
        $lh = $lhs !== null
            ? (isset($lhs['mult']) ? $lhs['mult'] * $fs : $lhs['px'])
            : ($f->ascent + $f->descent + $f->lineGap) * $k;
        $lead = ($lh - ($asc + $desc)) / 2;

        return [
            'asc' => $asc, 'desc' => $desc, 'lh' => $lh,
            'above' => $asc + $lead, 'below' => $desc + $lead,
            'xh' => $f->xHeight * $k, 'cap' => $f->capHeight * $k,
        ];
    }

    // ---- item collection -----------------------------------------------------------------------

    /** @param array<string,mixed> $style */
    private function collect(El $el, array $style, ?StyleSheet $sheet, array &$items, ?El $src): void
    {
        foreach ($el->children as $c) {
            if (is_string($c)) {
                $items[] = ['k' => 'text', 'text' => $c, 'style' => $style, 'src' => $src];
                continue;
            }
            if ($c->tag === 'br') {
                $items[] = ['k' => 'br'];
                continue;
            }
            if ($c->tag !== 'tspan' && $c->tag !== 'a') {
                continue;
            }
            $st = Style::compute($c, $style, $sheet);
            // Tag each computed style with a unique id so run-merging uses
            // JS reference-equality semantics (PHP arrays are value types).
            $st['_sid'] = ++$this->sidCounter;
            $em = $st['font-size'];
            $x = self::first($c->attrs['x'] ?? null, $em);
            $y = self::first($c->attrs['y'] ?? null, $em);
            $dx = self::first($c->attrs['dx'] ?? null, $em);
            $dy = self::first($c->attrs['dy'] ?? null, $em);
            if ($x !== null || $y !== null || $dx !== null || $dy !== null) {
                $items[] = ['k' => 'pos', 'x' => $x, 'y' => $y, 'dx' => $dx, 'dy' => $dy];
            }
            $this->collect($c, $st, $sheet, $items, $c);
        }
    }

    /**
     * @param array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>>
     */
    private function normalize(array $items, string $ws): array
    {
        $out = [];
        $prevSpace = true;
        foreach ($items as $it) {
            if ($it['k'] === 'br') {
                $out[] = $it;
                $prevSpace = true;
                continue;
            }
            if ($it['k'] === 'pos') {
                $out[] = $it;
                if (($it['x'] ?? null) !== null) {
                    $prevSpace = true;
                }
                continue;
            }
            $t = $it['text'];
            $tt = $it['style']['text-transform'];
            if ($tt === 'uppercase') {
                $t = mb_strtoupper($t, 'UTF-8');
            } elseif ($tt === 'lowercase') {
                $t = mb_strtolower($t, 'UTF-8');
            } elseif ($tt === 'capitalize') {
                // Same pattern/semantics as JS String.replace with /g (non-overlapping).
                $t = preg_replace_callback('/(^|\s)(\S)/u', fn ($m) => $m[1] . mb_strtoupper($m[2], 'UTF-8'), $t);
            }
            if ($ws === 'normal' || $ws === 'nowrap') {
                $t = preg_replace('/[ \t\r\n\f]+/', ' ', $t);
                if ($prevSpace && str_starts_with($t, ' ')) {
                    $t = substr($t, 1);
                }
                if ($t === '') {
                    continue;
                }
                $prevSpace = str_ends_with($t, ' ');
                $it['text'] = $t;
                $out[] = $it;
            } else {
                $parts = explode("\n", preg_replace("/\r\n?/", "\n", $t));
                foreach ($parts as $i => $ln) {
                    if ($i > 0) {
                        $out[] = ['k' => 'br'];
                    }
                    $ln = $ws === 'pre-line'
                        ? preg_replace('/[ \t\f]+/', ' ', $ln)
                        : str_replace("\t", '    ', $ln);
                    if ($ln !== '') {
                        $it2 = $it;
                        $it2['text'] = $ln;
                        $out[] = $it2;
                    }
                }
                $prevSpace = false;
            }
        }

        return $out;
    }

    private static function first(mixed $v, float $em): ?float
    {
        if ($v === null) {
            return null;
        }
        $parts = preg_split('/[\s,]+/', trim((string) $v));
        $first = $parts[0] ?? '';

        return Style::length($first, $em, 0, null);
    }

    // ---- public: lay out one <text> element ------------------------------------------------------

    /**
     * Returns [runs, bbox, lines, height, width, top?, lineInfo?] with absolute run positions.
     *
     * @param array<string,mixed> $style
     */
    public function layoutText(El $el, array $style, ?StyleSheet $sheet): array
    {
        $items = [];
        $this->collect($el, $style, $sheet, $items, null);
        $ws = $style['white-space'];
        $norm = $this->normalize($items, $ws);
        $em = (float) $style['font-size'];
        $x0 = self::first($el->attrs['x'] ?? null, $em) ?? 0;
        $y0 = self::first($el->attrs['y'] ?? null, $em) ?? 0;
        $dx0 = self::first($el->attrs['dx'] ?? null, $em) ?? 0;
        $dy0 = self::first($el->attrs['dy'] ?? null, $em) ?? 0;
        $inl = $style['inline-size'] ?? $el->attrs['inline-size'] ?? null;
        $W = $inl !== null ? Style::length($inl, $em, 0, 0) : 0;
        if ($W > 0) {
            $res = $this->block($norm, $style, $x0 + $dx0, $y0 + $dy0, (float) $W, $ws);
        } else {
            $res = $this->line($norm, $style, $x0 + $dx0, $y0 + $dy0);
        }
        // bbox from runs (SVG text bbox = glyph cells)
        $bx0 = INF;
        $by0 = INF;
        $bx1 = -INF;
        $by1 = -INF;
        foreach ($res['runs'] as $r) {
            $m = $this->metrics($r['style']);
            $bx0 = min($bx0, $r['x']);
            $bx1 = max($bx1, $r['x'] + $r['width']);
            $by0 = min($by0, $r['y'] - $m['asc']);
            $by1 = max($by1, $r['y'] + $m['desc']);
        }
        $res['bbox'] = count($res['runs'])
            ? ['x' => $bx0, 'y' => $by0, 'w' => $bx1 - $bx0, 'h' => $by1 - $by0]
            : ['x' => $x0, 'y' => $y0, 'w' => 0, 'h' => 0];

        return $res;
    }

    // Single-line / chunk mode (classic SVG text)
    private function line(array $items, array $style, float $x0, float $y0): array
    {
        $runs = [];
        $base = $this->metrics($style);
        $cx = $x0;
        $cy = $y0;
        $chunk = null;
        $open = function ($x) use (&$chunk) {
            $chunk = ['x' => $x, 'runs' => [], 'pre' => 0];
        };
        $close = function () use (&$chunk, &$runs, &$cx, $style) {
            if (!$chunk) {
                return;
            }
            $total = 0;
            foreach ($chunk['runs'] as $r) {
                $total += $r['pre'] + $r['width'];
            }
            $a = ($chunk['runs'][0] ?? null) !== null
                ? ($chunk['runs'][0]['style']['text-anchor'] ?? $style['text-anchor'])
                : $style['text-anchor'];
            $x = $chunk['x'] - ($a === 'middle' ? $total / 2 : ($a === 'end' ? $total : 0));
            foreach ($chunk['runs'] as $r) {
                $x += $r['pre'];
                $r['x'] = $x;
                $x += $r['width'];
                $runs[] = $r;
            }
            $cx = $chunk['x'] + $total;
            $chunk = null;
        };
        $open($cx);
        $pendingDx = 0;
        foreach ($items as $it) {
            if ($it['k'] === 'text') {
                $m = $this->metrics($it['style']);
                $chunk['runs'][] = [
                    'text' => $it['text'], 'style' => $it['style'], 'src' => $it['src'],
                    'width' => $this->width($it['text'], $it['style']),
                    'y' => $cy + $this->baselineShift($it['style'], $m),
                    'pre' => $pendingDx,
                ];
                $pendingDx = 0;
            } elseif ($it['k'] === 'br') {
                $close();
                $cy += $base['lh'];
                $open($x0);
            } else {
                if (($it['x'] ?? null) !== null || ($it['y'] ?? null) !== null) {
                    $close();
                    if (($it['y'] ?? null) !== null) {
                        $cy = $it['y'];
                    }
                    $open(($it['x'] ?? null) !== null ? $it['x'] : $cx);
                }
                if (!empty($it['dy'])) {
                    $cy += $it['dy'];
                }
                if (!empty($it['dx'])) {
                    $pendingDx += $it['dx'];
                }
                if (($it['x'] ?? null) !== null && !empty($it['dx'])) {
                    $chunk['x'] += $it['dx'];
                    $pendingDx -= $it['dx'];
                }
            }
        }
        $close();
        $width = 0;
        foreach ($runs as $r) {
            $width = max($width, $r['x'] + $r['width'] - $x0);
        }

        return [
            'runs' => $runs,
            'lines' => count($runs) ? 1 : 0,
            'height' => $base['lh'],
            'width' => $width,
        ];
    }

    /** @param array<string,mixed> $style */
    private function baselineShift(array $style, array $m): float
    {
        switch ($style['dominant-baseline']) {
            case 'middle':
                return $m['xh'] / 2;
            case 'central':
                return ($m['asc'] - $m['desc']) / 2;
            case 'hanging':
                return $m['asc'] * 0.8;
            case 'text-before-edge':
            case 'text-top':
                return $m['asc'];
            case 'text-after-edge':
            case 'text-bottom':
                return -$m['desc'];
            case 'ideographic':
                return -$m['desc'] * 0.5;
            case 'mathematical':
                return $m['xh'];
            default:
                return 0;
        }
    }

    // Block mode: inline-size wrapping
    private function block(array $items, array $style, float $x0, float $y0, float $W, string $ws): array
    {
        $atoms = $this->atoms($items);
        $wrap = $ws !== 'nowrap' && $ws !== 'pre';
        $trimLead = $ws === 'normal' || $ws === 'pre-line' || $ws === 'nowrap';
        $lines = $this->breakLines($atoms, $W, $wrap, $trimLead, $style);
        $align = $style['text-align'];
        $anchor = $style['text-anchor'];
        if (($align === 'start' || !$align) && $anchor === 'middle') {
            $align = 'center';
        } elseif (($align === 'start' || !$align) && $anchor === 'end') {
            $align = 'right';
        }
        if ($align === 'left') {
            $align = 'start';
        }
        if ($align === 'end') {
            $align = 'right';
        }
        $base = $this->metrics($style);
        $runs = [];
        $outLines = [];
        $baseline = null;
        $totalH = 0;
        $maxW = 0;
        foreach ($lines as $ln) {
            // merge atoms into runs
            $lr = [];
            foreach ($ln['atoms'] as $a) {
                $last = count($lr) ? $lr[count($lr) - 1] : null;
                if ($last && $last['style'] === $a['style'] && $last['src'] === $a['src']) {
                    $lr[count($lr) - 1]['text'] .= $a['s'];
                } else {
                    $lr[] = ['text' => $a['s'], 'style' => $a['style'], 'src' => $a['src']];
                }
            }
            $above = count($lr) ? 0 : $base['above'];
            $below = count($lr) ? 0 : $base['below'];
            $lw = 0;
            $nsp = 0;
            foreach ($lr as $ri => $r) {
                $rw = $this->width($r['text'], $r['style']);
                $lr[$ri]['width'] = $rw;
                $lw += $rw;
                $m = $this->metrics($r['style']);
                $above = max($above, $m['above']);
                $below = max($below, $m['below']);
                $nsp += substr_count($r['text'], ' ') + substr_count($r['text'], "\u{00A0}");
            }
            $extra = 0;
            if ($align === 'justify' && !$ln['forced'] && $nsp > 0 && $lw < $W) {
                $extra = ($W - $lw) / $nsp;
            }
            if ($extra) {
                $lw = 0;
                foreach ($lr as $ri => $r) {
                    $ws2 = $r['style']['word-spacing'] + $extra;
                    $lr[$ri]['ws'] = $ws2;
                    $st2 = $r['style'];
                    $st2['word-spacing'] = $ws2;
                    $lr[$ri]['width'] = $this->width($r['text'], $st2);
                    $lw += $lr[$ri]['width'];
                }
            }
            $baseline = $baseline === null ? $y0 : $baseline + ($outLines[count($outLines) - 1]['below']) + $above;
            $x = $x0 + ($align === 'center' ? ($W - $lw) / 2 : ($align === 'right' ? $W - $lw : 0));
            foreach ($lr as $ri => $r) {
                $lr[$ri]['x'] = $x;
                $lr[$ri]['y'] = $baseline;
                $x += $r['width'];
                $runs[] = $lr[$ri];
            }
            $outLines[] = ['above' => $above, 'below' => $below, 'baseline' => $baseline, 'width' => $lw];
            $totalH += $above + $below;
            $maxW = max($maxW, $lw);
        }
        $top = count($outLines) ? $outLines[0]['baseline'] - $outLines[0]['above'] : $y0;

        return [
            'runs' => $runs, 'lines' => count($outLines), 'height' => $totalH,
            'width' => $maxW, 'top' => $top, 'lineInfo' => $outLines,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function atoms(array $items): array
    {
        $atoms = [];
        foreach ($items as $it) {
            if ($it['k'] === 'br') {
                $atoms[] = ['k' => 'br'];
                continue;
            }
            if ($it['k'] !== 'text') {
                continue;
            }
            if (!preg_match_all('/( +|\x{00A0}+)|([^ \x{00A0}]+)/u', $it['text'], $mm, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($mm as $m) {
                if (($m[1] ?? '') !== '') {
                    if (str_starts_with($m[1], "\u{00A0}")) {
                        $atoms[] = [
                            'k' => 'word', 's' => $m[1], 'style' => $it['style'], 'src' => $it['src'],
                            'width' => $this->width($m[1], $it['style']), 'breakAfter' => false,
                        ];
                    } else {
                        $atoms[] = [
                            'k' => 'space', 's' => $m[1], 'style' => $it['style'], 'src' => $it['src'],
                            'width' => $this->width($m[1], $it['style']),
                        ];
                    }
                    continue;
                }
                $w = $m[2];
                $chars = Chars::split($w);
                $piece = '';
                $flush = function ($breakAfter) use (&$piece, &$atoms, $it) {
                    if ($piece !== '') {
                        $atoms[] = [
                            'k' => 'word', 's' => $piece, 'style' => $it['style'], 'src' => $it['src'],
                            'width' => $this->width($piece, $it['style']), 'breakAfter' => $breakAfter,
                        ];
                    }
                    $piece = '';
                };
                $nc = count($chars);
                foreach ($chars as $i => $ch) {
                    if (preg_match(self::CJK, $ch)) {
                        $flush(true);
                        $piece = $ch;
                        $flush(true);
                        continue;
                    }
                    $piece .= $ch;
                    if (isset(self::$hyph[$ch]) && $i > 0 && $i < $nc - 1
                        && preg_match('/[\p{L}\p{N}]/u', $chars[$i - 1]) && !isset(self::$hyph[$chars[$i + 1]])) {
                        $flush(true);
                    }
                }
                $flush(false);
            }
        }

        return $atoms;
    }

    /**
     * @param array<int,array<string,mixed>> $atoms
     * @return array<int,array{atoms:array,width:float,forced:bool}>
     */
    private function breakLines(array $atoms, float $W, bool $wrap, bool $trimLead, array $baseStyle): array
    {
        $lines = [];
        $line = ['atoms' => [], 'width' => 0, 'forced' => false];
        $pending = [];
        $finish = function ($forced) use (&$lines, &$line, &$pending) {
            while (count($line['atoms']) && $line['atoms'][count($line['atoms']) - 1]['k'] === 'space') {
                array_pop($line['atoms']);
            }
            $line['forced'] = $forced;
            $lines[] = $line;
            $line = ['atoms' => [], 'width' => 0, 'forced' => false];
            $pending = [];
        };
        $split = function ($unit) use (&$line, $W, $finish) {
            // overflow-wrap: break-word, splitting an over-long word by characters
            foreach ($unit as $a) {
                foreach (Chars::split($a['s']) as $ch) {
                    $cw = $this->width($ch, $a['style']);
                    if (count($line['atoms']) && $line['width'] + $cw > $W + 0.01) {
                        $finish(false);
                    }
                    $line['atoms'][] = ['k' => 'word', 's' => $ch, 'style' => $a['style'], 'src' => $a['src'], 'width' => $cw];
                    $line['width'] += $cw;
                }
            }
        };
        $place = function ($unit) use (&$line, &$pending) {
            foreach ($pending as $p) {
                $line['atoms'][] = $p;
                $line['width'] += $p['width'];
            }
            $pending = [];
            foreach ($unit as $a) {
                $line['atoms'][] = $a;
                $line['width'] += $a['width'];
            }
        };
        $i = 0;
        $n = count($atoms);
        while ($i < $n) {
            $a = $atoms[$i];
            if ($a['k'] === 'br') {
                $finish(true);
                $i++;
                continue;
            }
            if ($a['k'] === 'space') {
                if (!(count($line['atoms']) === 0 && $trimLead)) {
                    $pending[] = $a;
                }
                $i++;
                continue;
            }
            $unit = [$a];
            $w = $a['width'];
            $j = $i;
            while (!($atoms[$j]['breakAfter'] ?? false) && $j + 1 < $n && ($atoms[$j + 1]['k'] ?? null) === 'word') {
                $j++;
                $unit[] = $atoms[$j];
                $w += $atoms[$j]['width'];
            }
            $i = $j + 1;
            $pw = 0;
            if (count($line['atoms'])) {
                foreach ($pending as $p) {
                    $pw += $p['width'];
                }
            }
            if (!$wrap || count($line['atoms']) === 0 || $line['width'] + $pw + $w <= $W + 0.01) {
                if (count($line['atoms']) === 0 && $wrap && $w > $W + 0.01) {
                    $split($unit);
                } else {
                    $place($unit);
                }
            } else {
                $finish(false);
                if ($wrap && $w > $W + 0.01) {
                    $split($unit);
                } else {
                    $place($unit);
                }
            }
        }
        $lastAtom = $n ? $atoms[$n - 1] : null;
        if (count($line['atoms']) || count($pending) || !count($lines) || ($lastAtom && ($lastAtom['k'] ?? null) === 'br')) {
            $finish(true);
        }

        return $lines;
    }
}
