<?php

declare(strict_types=1);

namespace Folio;

use Folio\Util\Fmt;

/**
 * Tree resolution: replace every <text> in the tree with explicitly
 * positioned tspans. Port of resolveTree/resolveText in folio/src/layout.js.
 */
final class TreeResolver
{
    private const STRIP = [
        'x', 'y', 'dx', 'dy', 'inline-size', 'text-anchor', 'dominant-baseline',
        'text-align', 'rotate', 'textLength', 'lengthAdjust',
    ];

    /** @param array<string,mixed> $parentStyle */
    public static function resolveTree(El|string $el, array $parentStyle, ?StyleSheet $sheet, TextLayout $layout): El|string
    {
        if (is_string($el)) {
            return $el;
        }
        $style = Style::compute($el, $parentStyle, $sheet);
        if ($el->tag === 'text') {
            return self::resolveText($el, $style, $sheet, $layout);
        }
        $out = new El($el->tag, $el->attrs);
        foreach ($el->children as $c) {
            $out->children[] = self::resolveTree($c, $style, $sheet, $layout);
        }

        return $out;
    }

    /** @param array<string,mixed> $style */
    public static function resolveText(El $el, array $style, ?StyleSheet $sheet, TextLayout $layout): El
    {
        $res = $layout->layoutText($el, $style, $sheet);
        $out = new El('text', $el->attrs);
        foreach (self::STRIP as $k) {
            unset($out->attrs[$k]);
        }
        $out->attrs['text-anchor'] = 'start';
        $out->attrs['xml:space'] = 'preserve';
        if (isset($out->attrs['style'])) {
            $out->attrs['style'] = preg_replace('/(inline-size|text-anchor|text-align|dominant-baseline)\s*:[^;]*;?/', '', $out->attrs['style']);
        }
        foreach ($res['runs'] as $r) {
            $t = new El('tspan', $r['src'] instanceof El ? $r['src']->attrs : []);
            foreach (self::STRIP as $k) {
                unset($t->attrs[$k]);
            }
            $t->attrs['x'] = Fmt::fmt($r['x']);
            $t->attrs['y'] = Fmt::fmt($r['y']);
            if (!empty($r['ws'])) {
                $t->attrs['word-spacing'] = Fmt::fmt($r['ws']);
            }
            if (isset($t->attrs['style'])) {
                $t->attrs['style'] = preg_replace('/(inline-size|text-anchor|text-align|dominant-baseline)\s*:[^;]*;?/', '', $t->attrs['style']);
            }
            $t->children = [$r['text']];
            $out->children[] = $t;
        }
        $out->layout = [
            'bbox' => $res['bbox'], 'height' => $res['height'],
            'width' => $res['width'], 'lines' => $res['lines'],
            'top' => $res['top'] ?? null,
        ];

        return $out;
    }
}
