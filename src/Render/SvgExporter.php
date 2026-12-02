<?php

declare(strict_types=1);

namespace Folio\Render;

use Folio\El;
use Folio\Font\Registry as FontRegistry;
use Folio\Style;
use Folio\StyleSheet;
use Folio\TextLayout;
use Folio\Util\Bytes;
use Folio\Util\Chars;
use Folio\Util\Fmt;

/**
 * Resolved tree -> standalone SVG string. Text is exported either as outlines
 * ("path", pixel-identical everywhere) or as live <text> with the used fonts
 * embedded as base64 @font-face ("text").
 * Port of folio/src/render/svg.js.
 */
class SvgExporter
{
    private const GLYPH_STRIP = [
        'font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true,
        'letter-spacing' => true, 'word-spacing' => true, 'text-decoration' => true,
        'line-height' => true, 'text-align' => true, 'white-space' => true, 'xml:space' => true,
        'text-anchor' => true, 'font-kerning' => true, 'x' => true, 'y' => true,
        'dx' => true, 'dy' => true,
    ];

    private StyleSheet $sheet;
    private TextLayout $layout;
    private string $mode;
    /** @var array<int,\Folio\Font\Face> */
    private array $used = [];

    /**
     * @param array{fonts?:FontRegistry,layout:TextLayout,textMode?:string,embedFonts?:bool,pretty?:bool} $opts
     */
    public static function export(El $root, array $opts): string
    {
        $self = new self();
        $self->layout = $opts['layout'];
        $self->mode = $opts['textMode'] ?? 'path';
        $self->sheet = new StyleSheet($root);

        $out = $self->walk($root, Style::root());
        $out->attrs['xmlns'] = 'http://www.w3.org/2000/svg';
        $out->attrs['xmlns:xlink'] = 'http://www.w3.org/1999/xlink';
        if ($self->mode === 'text' && ($opts['embedFonts'] ?? true) && count($self->used)) {
            $css = '';
            foreach ($self->used as $face) {
                $mime = $face->font->isCFF ? 'font/otf' : 'font/ttf';
                $fmtName = $face->font->isCFF ? 'opentype' : 'truetype';
                $css .= "@font-face{font-family:'{$face->family}';font-weight:{$face->weight};font-style:{$face->style};src:url(data:{$mime};base64," . Bytes::toBase64($face->bytes) . ") format('{$fmtName}');}";
            }
            $defs = null;
            foreach ($out->children as $c) {
                if ($c instanceof El && $c->tag === 'defs') {
                    $defs = $c;
                    break;
                }
            }
            if (!$defs) {
                $defs = new El('defs');
                array_unshift($out->children, $defs);
            }
            array_unshift($defs->children, new El('style', ['type' => 'text/css'], [$css]));
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . El::serialize($out, ['indent' => !empty($opts['pretty']) ? '  ' : '']);
    }

    /** @param array<string,mixed> $pst */
    private function walk(El|string $el, array $pst): El|string
    {
        if (is_string($el)) {
            return $el;
        }
        $st = Style::compute($el, $pst, $this->sheet);
        if ($el->tag === 'text') {
            return $this->convertText($el, $st);
        }
        $o = new El($el->tag, $el->attrs);
        if (!empty($o->attrs['href']) && empty($o->attrs['xlink:href'])
            && preg_match('/^(image|use|a|linearGradient|radialGradient|pattern)$/', $o->tag)) {
            $o->attrs['xlink:href'] = $o->attrs['href'];
        }
        $o->children = array_map(fn ($c) => $this->walk($c, $st), $el->children);

        return $o;
    }

    /** @param array<string,mixed> $st */
    private function convertText(El $el, array $st): El
    {
        if ($this->mode === 'path') {
            $tsp = array_values(array_filter($el->els(), fn ($t) => $t->tag === 'tspan'));
            $g = new El('g', []);
            foreach ($el->attrs as $k => $v) {
                if (!isset(self::GLYPH_STRIP[$k])) {
                    $g->attrs[$k] = $v;
                }
            }
            if (isset($g->attrs['style'])) {
                $s = implode(';', array_values(array_filter(
                    explode(';', $g->attrs['style']),
                    fn ($d) => !preg_match('/^\s*(font|letter|word|text|line|white)/i', $d)
                )));
                if ($s !== '') {
                    $g->attrs['style'] = $s;
                } else {
                    unset($g->attrs['style']);
                }
            }
            $label = trim(implode('', array_map(fn ($t) => $t->text(), $tsp)));
            if ($label !== '') {
                $g->attrs['aria-label'] = $label;
            }
            foreach ($tsp as $t) {
                $ts = Style::compute($t, $st, $this->sheet);
                $text = $t->text();
                $face = $this->layout->face($ts, $text);
                if ($face->font->isCFF) {
                    // outlines unavailable
                    $this->mode = 'text';

                    return $this->convertTextLive($el, $st);
                }
                $f = $face->font;
                $fs = $ts['font-size'];
                $k = $fs / $f->unitsPerEm;
                $x = (float) $t->attrs['x'];
                $y = (float) $t->attrs['y'];
                $d = '';
                $prev = -1;
                $x0 = $x;
                foreach (Chars::each($text) as [$ch, $cp]) {
                    $cp = FontRegistry::normalizeCp($cp);
                    $gid = $f->glyphIndex($cp);
                    if ($prev >= 0 && $this->layout->kerning) {
                        $x += $f->kerning($prev, $gid) * $k;
                    }
                    $d .= $f->glyphPath($gid, $fs, $x, $y);
                    $x += $f->advance($gid) * $k + $ts['letter-spacing'] + (($cp === 32 || $cp === 160) ? $ts['word-spacing'] : 0);
                    $prev = $gid;
                }
                $deco = $ts['text-decoration'] ?? '';
                $w = $x - $x0;
                $th = max(0.5, $f->underlineThickness * $k);
                $paint = [];
                foreach ($t->attrs as $key => $v) {
                    if (!isset(self::GLYPH_STRIP[$key])) {
                        $paint[$key] = $v;
                    }
                }
                unset($paint['style']);
                if (!empty($t->attrs['style'])) {
                    $s = implode(';', array_values(array_filter(
                        explode(';', $t->attrs['style']),
                        fn ($dd) => !preg_match('/^\s*(font|letter|word|text|line|white)/i', $dd)
                    )));
                    if ($s !== '') {
                        $paint['style'] = $s;
                    }
                }
                if ($d !== '') {
                    $g->children[] = new El('path', array_merge(['d' => $d], $paint));
                }
                $rp = $paint;
                if (!isset($rp['fill'])) {
                    $fl = ($ts['fill'] && $ts['fill'] !== $st['fill']) ? $ts['fill'] : null;
                    if ($fl !== null) {
                        $rp['fill'] = $fl;
                    }
                }
                unset($rp['stroke'], $rp['stroke-width']);
                $rectFill = $ts['fill'] === 'currentColor' ? $ts['color'] : $ts['fill'];
                if (preg_match('/underline/', $deco)) {
                    $attrs = array_merge(['x' => Fmt::fmt($x0), 'y' => Fmt::fmt($y - $f->underlinePosition * $k - $th / 2), 'width' => Fmt::fmt($w), 'height' => Fmt::fmt($th)], $rp);
                    $attrs['fill'] = $rectFill;
                    $g->children[] = new El('rect', $attrs);
                }
                if (preg_match('/line-through/', $deco)) {
                    $attrs = array_merge(['x' => Fmt::fmt($x0), 'y' => Fmt::fmt($y - $f->xHeight * $k * 0.55 - $th / 2), 'width' => Fmt::fmt($w), 'height' => Fmt::fmt($th)], $rp);
                    $attrs['fill'] = $rectFill;
                    $g->children[] = new El('rect', $attrs);
                }
            }

            return $g;
        }

        return $this->convertTextLive($el, $st);
    }

    /** @param array<string,mixed> $st */
    private function convertTextLive(El $el, array $st): El
    {
        $o = new El('text', $el->attrs);
        $css = 'font-variant-ligatures:none;font-kerning:' . ($this->layout->kerning ? 'normal' : 'none');
        $o->attrs['style'] = (isset($o->attrs['style']) ? preg_replace('/;?$/', ';', $o->attrs['style']) : '') . $css;
        foreach ($el->els() as $t) {
            $ts = Style::compute($t, $st, $this->sheet);
            $text = $t->text();
            $face = $this->layout->face($ts, $text);
            $this->used[$face->id] = $face;
            $n = new El('tspan', $t->attrs);
            $n->attrs['font-family'] = "'{$face->family}'";
            $n->attrs['font-weight'] = (string) $face->weight;
            $n->attrs['font-style'] = $face->style;
            $n->children = [$text];
            $o->children[] = $n;
        }

        return $o;
    }
}
