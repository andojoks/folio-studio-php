<?php

declare(strict_types=1);

namespace Folio;

/**
 * CSS-ish style cascade for SVG: presentation attributes < <style> rules < style="" attribute.
 * Port of folio/src/style.js.
 */
final class Style
{
    private const INHERITED = [
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-opacity', 'stroke-width',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset',
        'font-family', 'font-size', 'font-weight', 'font-style', 'letter-spacing', 'word-spacing', 'text-anchor',
        'text-decoration', 'line-height', 'text-align', 'white-space', 'color', 'visibility', 'overflow-wrap',
        'text-transform', 'dominant-baseline', 'clip-rule', 'font-kerning', 'direction',
    ];

    private const KNOWN = [
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-opacity', 'stroke-width',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset',
        'font-family', 'font-size', 'font-weight', 'font-style', 'letter-spacing', 'word-spacing', 'text-anchor',
        'text-decoration', 'line-height', 'text-align', 'white-space', 'color', 'visibility', 'overflow-wrap',
        'text-transform', 'dominant-baseline', 'clip-rule', 'font-kerning', 'direction',
        'opacity', 'display', 'stop-color', 'stop-opacity', 'clip-path', 'mask', 'overflow', 'inline-size',
    ];

    public const DEFAULTS = [
        'fill' => '#000', 'fill-opacity' => 1, 'fill-rule' => 'nonzero', 'stroke' => 'none',
        'stroke-opacity' => 1, 'stroke-width' => 1,
        'stroke-linecap' => 'butt', 'stroke-linejoin' => 'miter', 'stroke-miterlimit' => 4,
        'stroke-dasharray' => null, 'stroke-dashoffset' => 0,
        'font-family' => 'sans-serif', 'font-size' => 16, 'font-weight' => 400, 'font-style' => 'normal',
        'letter-spacing' => 0, 'word-spacing' => 0, 'text-anchor' => 'start',
        'text-decoration' => 'none', 'line-height' => null,
        'text-align' => 'start', 'white-space' => 'normal', 'color' => '#000',
        'visibility' => 'visible', 'overflow-wrap' => 'break-word',
        'text-transform' => 'none', 'dominant-baseline' => 'auto',
        'clip-rule' => 'nonzero', 'font-kerning' => 'auto', 'direction' => 'ltr',
    ];

    private const UNITS = [
        'px' => 1, 'pt' => 96 / 72, 'pc' => 16, 'mm' => 96 / 25.4,
        'cm' => 96 / 2.54, 'in' => 96, 'q' => 96 / 101.6,
    ];

    public static function isKnown(string $k): bool
    {
        return in_array($k, self::KNOWN, true);
    }

    /**
     * Parse a CSS length to user units (px).
     */
    public static function length(mixed $v, float $em = 16, float $percentOf = 0, mixed $def = 0): mixed
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if ($v === null) {
            return $def;
        }
        if (!preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)\s*([a-z%]*)$/i', trim((string) $v), $m)) {
            return $def;
        }
        $n = (float) $m[1];
        $u = strtolower($m[2]);
        if ($u === '') {
            return $n;
        }
        if ($u === '%') {
            return $n * $percentOf / 100;
        }
        if ($u === 'em') {
            return $n * $em;
        }
        if ($u === 'rem') {
            return $n * 16;
        }
        if ($u === 'ex') {
            return $n * $em * 0.5;
        }

        return isset(self::UNITS[$u]) ? $n * self::UNITS[$u] : $def;
    }

    /**
     * Split declarations on ';' while respecting (), quotes (so url(data:...;base64,..) survives).
     *
     * @return string[]
     */
    public static function splitDecls(string $s): array
    {
        $out = [];
        $depth = 0;
        $q = '';
        $cur = '';
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $ch = $s[$i];
            if ($q !== '') {
                $cur .= $ch;
                if ($ch === $q) {
                    $q = '';
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $q = $ch;
                $cur .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            }
            if ($ch === ')') {
                $depth--;
            }
            if ($ch === ';' && $depth === 0) {
                $out[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        if (trim($cur) !== '') {
            $out[] = $cur;
        }

        return $out;
    }

    /** @return array<string,string> */
    public static function parseDecls(string $s): array
    {
        $o = [];
        foreach (self::splitDecls($s) as $d) {
            $i = strpos($d, ':');
            if ($i !== false && $i > 0) {
                $o[strtolower(trim(substr($d, 0, $i)))] = trim(preg_replace('/!important/i', '', substr($d, $i + 1)) ?? '');
            }
        }

        return $o;
    }

    /**
     * Compute an element's style given its parent's computed style.
     *
     * @param array<string,mixed>|null $parent
     */
    public static function compute(El $el, ?array $parent, ?StyleSheet $sheet): array
    {
        $st = [];
        foreach (self::INHERITED as $k) {
            $st[$k] = $parent !== null ? $parent[$k] : self::DEFAULTS[$k];
        }
        $raw = [];
        foreach ($el->attrs as $k => $v) {
            if (self::isKnown($k)) {
                $raw[$k] = $v;
            }
        }
        if ($sheet) {
            $r = $sheet->match($el);
            if ($r) {
                foreach ($r as $k => $v) {
                    $raw[$k] = $v;
                }
            }
        }
        if (isset($el->attrs['style'])) {
            foreach (self::parseDecls($el->attrs['style']) as $k => $v) {
                $raw[$k] = $v;
            }
        }
        $pfs = $parent !== null ? $parent['font-size'] : 16;
        // font-size first: other lengths (em) depend on it
        if (isset($raw['font-size'])) {
            $v = trim((string) $raw['font-size']);
            $kw = [
                'xx-small' => 9, 'x-small' => 10, 'small' => 13, 'medium' => 16,
                'large' => 18, 'x-large' => 24, 'xx-large' => 32,
            ];
            $st['font-size'] = $kw[$v]
                ?? ($v === 'larger' ? $pfs * 1.2 : ($v === 'smaller' ? $pfs / 1.2 : self::length($v, $pfs, $pfs, $pfs)));
        }
        $fs = $st['font-size'];
        foreach ($raw as $k => $rv) {
            $v = trim((string) $rv);
            if ($v === 'inherit' || $k === 'font-size') {
                continue;
            }
            switch ($k) {
                case 'font-weight':
                    $base = $parent !== null ? $parent['font-weight'] : 400;
                    $st[$k] = $v === 'bold' ? 700
                        : ($v === 'normal' ? 400
                        : ($v === 'bolder' ? min(900, $base + 300)
                        : ($v === 'lighter' ? max(100, $base - 300)
                        : ((int) $v ?: 400))));
                    break;
                case 'fill-opacity':
                case 'stroke-opacity':
                case 'opacity':
                case 'stop-opacity':
                    $st[$k] = max(0, min(1, str_ends_with($v, '%') ? ((float) $v) / 100 : (float) $v));
                    break;
                case 'stroke-width':
                case 'letter-spacing':
                case 'word-spacing':
                case 'stroke-dashoffset':
                    $st[$k] = $v === 'normal' ? 0 : self::length($v, $fs, 100);
                    break;
                case 'stroke-miterlimit':
                    $st[$k] = (float) $v ?: 4;
                    break;
                case 'stroke-dasharray':
                    if ($v === 'none') {
                        $st[$k] = null;
                    } else {
                        $parts = preg_split('/[\s,]+/', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                        $st[$k] = array_map(fn ($x) => self::length($x, $fs), $parts);
                    }
                    break;
                case 'line-height':
                    if ($v === 'normal') {
                        $st[$k] = null;
                    } elseif (preg_match('/^[\d.]+$/', $v)) {
                        $st[$k] = ['mult' => (float) $v];
                    } elseif (str_ends_with($v, '%')) {
                        $st[$k] = ['mult' => ((float) $v) / 100];
                    } else {
                        $st[$k] = ['px' => self::length($v, $fs)];
                    }
                    break;
                case 'font-family':
                    $st[$k] = $v;
                    break;
                default:
                    $st[$k] = $v;
            }
        }
        // non-inherited
        $st['opacity'] = isset($raw['opacity']) ? $st['opacity'] : 1;
        $st['display'] = $raw['display'] ?? 'inline';
        $st['stop-color'] = $raw['stop-color'] ?? '#000';
        $st['stop-opacity'] = isset($raw['stop-opacity']) ? $st['stop-opacity'] : 1;

        return $st;
    }

    /** @return array<string,mixed> */
    public static function root(array $overrides = []): array
    {
        return array_merge(self::DEFAULTS, ['opacity' => 1, 'display' => 'inline'], $overrides);
    }
}
