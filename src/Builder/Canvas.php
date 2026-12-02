<?php

declare(strict_types=1);

namespace Folio\Builder;

use Folio\Binder;
use Folio\El;
use Folio\Folio;
use Folio\Render\Images;
use Folio\Style;
use Folio\Util\Bytes;
use Folio\Util\Fmt;

/**
 * Drawing methods shared by Page, Layer and Group.
 * Port of the Canvas class in folio/src/builder.js.
 */
class Canvas
{
    private const ALIAS = [
        'color' => 'fill', 'size' => 'font-size', 'font' => 'font-family',
        'weight' => 'font-weight', 'align' => 'text-align', 'anchor' => 'text-anchor',
        'dash' => 'stroke-dasharray', 'lineWidth' => 'stroke-width', 'radius' => 'rx',
    ];

    public Folio $doc;
    public Page $page;
    public El $el;
    /** @var El[] */
    public array $chain;

    /** @param El[] $chain */
    public function __construct(Folio $doc, ?Page $page, El $target, array $chain)
    {
        $this->doc = $doc;
        if ($page !== null) {
            $this->page = $page;
        }
        $this->el = $target;
        $this->chain = $chain;
    }

    /**
     * Convert builder options to SVG attributes.
     *
     * @param array<string,mixed> $opts
     * @param string[] $skip
     * @return array<string,string>
     */
    public static function attrs(array $opts = [], array $skip = []): array
    {
        $out = [];
        foreach ($opts as $k => $v) {
            if ($v === null || $v === false || in_array($k, $skip, true)) {
                continue;
            }
            if ($k === 'bold') {
                if ($v) {
                    $out['font-weight'] = '700';
                }
                continue;
            }
            if ($k === 'italic') {
                if ($v) {
                    $out['font-style'] = 'italic';
                }
                continue;
            }
            if ($k === 'underline') {
                if ($v) {
                    $out['text-decoration'] = 'underline';
                }
                continue;
            }
            if ($k === 'strike') {
                if ($v) {
                    $out['text-decoration'] = 'line-through';
                }
                continue;
            }
            $k = self::ALIAS[$k] ?? $k;
            $k = preg_replace_callback('/[A-Z]/', fn ($m) => '-' . strtolower($m[0]), $k);
            if (is_array($v)) {
                $v = implode(' ', array_map(fn ($e) => is_int($e) || is_float($e) ? Fmt::str($e) : Fmt::jsString($e), array_values($v)));
            } elseif (is_int($v) || is_float($v)) {
                $v = Fmt::fmt($v);
            } elseif (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            } else {
                $v = (string) $v;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * @param string|array<int> $src bytes, data URI or file path
     */
    public static function toDataURI(string|array $src): string
    {
        if (is_string($src) && str_starts_with($src, 'data:')) {
            return $src;
        }
        $bytes = is_string($src) && !self::looksLikeBytes($src) ? self::readFile($src) : self::toBytes($src);
        $kind = Images::sniff($bytes);
        if (!$kind) {
            throw new \RuntimeException('Unrecognized image data (expected PNG, JPEG or SVG)');
        }
        $mime = ['png' => 'image/png', 'jpeg' => 'image/jpeg', 'svg' => 'image/svg+xml'][$kind];

        return "data:{$mime};base64," . Bytes::toBase64($bytes);
    }

    /**
     * @param string|array<int> $src
     * @return array{w:int,h:int}|null
     */
    public static function imageSize(string|array $src): ?array
    {
        if (is_string($src) && str_starts_with($src, 'data:')) {
            $comma = strpos($src, ',');
            $b = Bytes::fromBase64($comma === false ? $src : substr($src, $comma + 1));
        } else {
            $bytes = is_string($src) && !self::looksLikeBytes($src) ? self::readFile($src) : self::toBytes($src);
            $b = $bytes;
        }
        $k = Images::sniff($b);
        if ($k === 'jpeg') {
            $j = Images::parseJPEG($b);

            return ['w' => $j['width'], 'h' => $j['height']];
        }
        if ($k === 'png') {
            $p = Images::parsePNG($b);

            return ['w' => $p['width'], 'h' => $p['height']];
        }

        return null;
    }

    /**
     * @param string|array<int> $src
     */
    private static function toBytes(string|array $src): string
    {
        return is_array($src) ? pack('C*', ...array_values($src)) : $src;
    }

    private static function readFile(string $path): string
    {
        // Remote URLs go through Images::fetchUrl (proxy-aware); local paths
        // are read directly, as before.
        if (preg_match('/^https?:/i', $path)) {
            return Images::fetchUrl($path);
        }
        $b = @file_get_contents($path);
        if ($b === false) {
            throw new \RuntimeException("Cannot read file \"{$path}\"");
        }

        return $b;
    }

    /**
     * Bytes-vs-path heuristic (PHP strings carry both): a string containing
     * a NUL byte, invalid UTF-8 (binary image data), or starting with '<'
     * (SVG markup) is treated as raw bytes, otherwise as a file path.
     */
    private static function looksLikeBytes(string $s): bool
    {
        return str_contains($s, "\0") || !mb_check_encoding($s, 'UTF-8') || str_starts_with(ltrim($s), '<');
    }

    /** @param array<int|string|array{offset?:float,color?:string,opacity?:float}> $stops */
    private static function normStops(array $stops): array
    {
        $n = count($stops);

        return array_map(function ($s, $i) use ($n) {
            if (is_string($s)) {
                return ['offset' => $n > 1 ? $i / ($n - 1) : 0, 'color' => $s, 'opacity' => null];
            }
            if (is_array($s) && array_is_list($s)) {
                return ['offset' => $s[0], 'color' => $s[1], 'opacity' => $s[2] ?? null];
            }

            return ['offset' => $s['offset'] ?? ($n > 1 ? $i / ($n - 1) : 0), 'color' => $s['color'], 'opacity' => $s['opacity'] ?? null];
        }, array_values($stops), array_keys(array_values($stops)));
    }

    /** @param array<string,string> $a @param array<El|string> $children */
    protected function add(string $tag, array $a, array $children = []): El
    {
        $e = new El($tag, $a, $children);
        $this->el->children[] = $e;

        return $e;
    }

    /** Computed style of an element as if appended to this canvas. */
    protected function style(El $el): array
    {
        $st = Style::root();
        foreach ($this->chain as $a) {
            $st = Style::compute($a, $st, null);
        }

        return Style::compute($el, $st, null);
    }

    // ---- shapes ----------------------------------------------------------------------------------

    /** @param array<string,mixed> $o */
    public function rect(float|int $x, float|int $y, float|int $w, float|int $h, array $o = []): El
    {
        return $this->add('rect', array_merge(['x' => Fmt::fmt($x), 'y' => Fmt::fmt($y), 'width' => Fmt::fmt($w), 'height' => Fmt::fmt($h)], self::attrs($o)));
    }

    /** @param array<string,mixed> $o */
    public function circle(float|int $cx, float|int $cy, float|int $r, array $o = []): El
    {
        return $this->add('circle', array_merge(['cx' => Fmt::fmt($cx), 'cy' => Fmt::fmt($cy), 'r' => Fmt::fmt($r)], self::attrs($o)));
    }

    /** @param array<string,mixed> $o */
    public function ellipse(float|int $cx, float|int $cy, float|int $rx, float|int $ry, array $o = []): El
    {
        return $this->add('ellipse', array_merge(['cx' => Fmt::fmt($cx), 'cy' => Fmt::fmt($cy), 'rx' => Fmt::fmt($rx), 'ry' => Fmt::fmt($ry)], self::attrs($o)));
    }

    /** @param array<string,mixed> $o */
    public function line(float|int $x1, float|int $y1, float|int $x2, float|int $y2, array $o = []): El
    {
        return $this->add('line', array_merge(['x1' => Fmt::fmt($x1), 'y1' => Fmt::fmt($y1), 'x2' => Fmt::fmt($x2), 'y2' => Fmt::fmt($y2), 'stroke' => '#000'], self::attrs($o)));
    }

    /** @param array<string,mixed> $o */
    public function polyline(array $pts, array $o = []): El
    {
        return $this->add('polyline', array_merge(['points' => self::flatPoints($pts), 'fill' => 'none'], self::attrs($o)));
    }

    /** @param array<string,mixed> $o */
    public function polygon(array $pts, array $o = []): El
    {
        return $this->add('polygon', array_merge(['points' => self::flatPoints($pts)], self::attrs($o)));
    }

    private static function flatPoints(array $pts): string
    {
        $flat = [];
        array_walk_recursive($pts, function ($v) use (&$flat) {
            $flat[] = is_int($v) || is_float($v) ? Fmt::str($v) : Fmt::jsString($v);
        });

        return implode(' ', $flat);
    }

    /** @param array<string,mixed> $o */
    public function path(string $d, array $o = []): El
    {
        return $this->add('path', array_merge(['d' => $d], self::attrs($o)));
    }

    // ---- structure ---------------------------------------------------------------------------------

    /** @param array<string,mixed> $o */
    public function group(array $o = []): Canvas
    {
        $g = $this->add('g', self::attrs($o));

        return new Canvas($this->doc, $this->page, $g, [...$this->chain, $g]);
    }

    public function link(string $href, float|int $x, float|int $y, float|int $w, float|int $h): El
    {
        $a = $this->add('a', ['href' => $href]);
        $a->append(new El('rect', ['x' => Fmt::fmt($x), 'y' => Fmt::fmt($y), 'width' => Fmt::fmt($w), 'height' => Fmt::fmt($h), 'fill' => 'none']));

        return $a;
    }

    /**
     * Insert raw SVG markup (optionally data-bound) scaled into the box x,y,width,height.
     *
     * @param array{x?:float|int,y?:float|int,width?:float|int,height?:float|int,data?:array<string,mixed>|object} $o
     */
    public function svg(string $markup, array $o = []): El
    {
        $x = $o['x'] ?? 0;
        $y = $o['y'] ?? 0;
        $root = El::parse(isset($o['data']) ? Binder::bindTemplate($markup, $o['data']) : $markup);
        $e = $root->clone();
        $e->tag = 'svg';
        $e->attrs['x'] = Fmt::fmt($x);
        $e->attrs['y'] = Fmt::fmt($y);
        if (isset($o['width'])) {
            $e->attrs['width'] = Fmt::fmt($o['width']);
        }
        if (isset($o['height'])) {
            $e->attrs['height'] = Fmt::fmt($o['height']);
        }
        unset($e->attrs['xmlns'], $e->attrs['xmlns:xlink']);
        $this->el->children[] = $e;

        return $e;
    }

    // ---- defs: gradients, patterns, clips -> return url(#id) -----------------------------------------

    protected function defs(): El
    {
        return $this->page->defs;
    }

    /**
     * @param array<int|string|array{offset?:float,color?:string,opacity?:float}> $stops
     * @param array{id?:string,angle?:float,x1?:mixed,y1?:mixed,x2?:mixed,y2?:mixed,units?:string,transform?:string} $o
     */
    public function linearGradient(array $stops, array $o = []): string
    {
        $id = $o['id'] ?? $this->doc->uid('lg');
        $a = ($o['angle'] ?? 180) * M_PI / 180;
        $dx = sin($a);
        $dy = -cos($a);
        $g = new El('linearGradient', ['id' => $id]);
        if (isset($o['x1']) || isset($o['x2']) || isset($o['y1']) || isset($o['y2'])) {
            $g->attrs += ['x1' => Fmt::jsString($o['x1'] ?? 0), 'y1' => Fmt::jsString($o['y1'] ?? 0), 'x2' => Fmt::jsString($o['x2'] ?? 1), 'y2' => Fmt::jsString($o['y2'] ?? 0)];
        } else {
            $g->attrs += ['x1' => Fmt::fmt(0.5 - $dx / 2), 'y1' => Fmt::fmt(0.5 - $dy / 2), 'x2' => Fmt::fmt(0.5 + $dx / 2), 'y2' => Fmt::fmt(0.5 + $dy / 2)];
        }
        if (isset($o['units'])) {
            $g->attrs['gradientUnits'] = $o['units'];
        }
        if (isset($o['transform'])) {
            $g->attrs['gradientTransform'] = $o['transform'];
        }
        foreach (self::normStops($stops) as $s) {
            $stop = ['offset' => Fmt::fmt($s['offset']), 'stop-color' => $s['color']];
            if ($s['opacity'] !== null) {
                $stop['stop-opacity'] = Fmt::jsString($s['opacity']);
            }
            $g->children[] = new El('stop', $stop);
        }
        $this->defs()->children[] = $g;

        return "url(#{$id})";
    }

    /**
     * @param array<int|string|array{offset?:float,color?:string,opacity?:float}> $stops
     * @param array{id?:string,cx?:mixed,cy?:mixed,r?:mixed,fx?:mixed,fy?:mixed,units?:string,transform?:string} $o
     */
    public function radialGradient(array $stops, array $o = []): string
    {
        $id = $o['id'] ?? $this->doc->uid('rg');
        $g = new El('radialGradient', ['id' => $id, 'cx' => Fmt::jsString($o['cx'] ?? '50%'), 'cy' => Fmt::jsString($o['cy'] ?? '50%'), 'r' => Fmt::jsString($o['r'] ?? '50%')]);
        if (isset($o['fx'])) {
            $g->attrs['fx'] = Fmt::jsString($o['fx']);
        }
        if (isset($o['fy'])) {
            $g->attrs['fy'] = Fmt::jsString($o['fy']);
        }
        if (isset($o['units'])) {
            $g->attrs['gradientUnits'] = $o['units'];
        }
        if (isset($o['transform'])) {
            $g->attrs['gradientTransform'] = $o['transform'];
        }
        foreach (self::normStops($stops) as $s) {
            $stop = ['offset' => Fmt::fmt($s['offset']), 'stop-color' => $s['color']];
            if ($s['opacity'] !== null) {
                $stop['stop-opacity'] = Fmt::jsString($s['opacity']);
            }
            $g->children[] = new El('stop', $stop);
        }
        $this->defs()->children[] = $g;

        return "url(#{$id})";
    }

    /**
     * Tiling pattern. `draw(canvas)` paints one tile of size w x h.
     *
     * @param callable(Canvas):void $draw
     * @param array{id?:string,transform?:string} $o
     */
    public function pattern(float|int $w, float|int $h, callable $draw, array $o = []): string
    {
        $id = $o['id'] ?? $this->doc->uid('pt');
        $p = new El('pattern', ['id' => $id, 'width' => Fmt::fmt($w), 'height' => Fmt::fmt($h), 'patternUnits' => 'userSpaceOnUse']);
        if (isset($o['transform'])) {
            $p->attrs['patternTransform'] = $o['transform'];
        }
        $this->defs()->children[] = $p;
        $draw(new Canvas($this->doc, $this->page, $p, [...$this->chain, $p]));

        return "url(#{$id})";
    }

    /**
     * @param callable(Canvas):void $draw
     * @param array{id?:string} $o
     */
    public function clipPath(callable $draw, array $o = []): string
    {
        $id = $o['id'] ?? $this->doc->uid('cp');
        $c = new El('clipPath', ['id' => $id]);
        $this->defs()->children[] = $c;
        $draw(new Canvas($this->doc, $this->page, $c, [...$this->chain, $c]));

        return "url(#{$id})";
    }

    // ---- text ----------------------------------------------------------------------------------------

    /**
     * Single line of text at baseline (x,y). o.align: left|center|right; o.baseline: top|middle|bottom|alphabetic.
     *
     * @param array<string,mixed> $o
     */
    public function text(string|int|float $str, float|int $x, float|int $y, array $o = []): El
    {
        $align = $o['align'] ?? null;
        $baseline = $o['baseline'] ?? null;
        unset($o['align'], $o['baseline']);
        $a = array_merge(['x' => Fmt::fmt($x), 'y' => Fmt::fmt($y)], self::attrs($o, ['align']));
        if ($align) {
            $a['text-anchor'] = ['left' => 'start', 'center' => 'middle', 'right' => 'end', 'start' => 'start', 'middle' => 'middle', 'end' => 'end'][$align] ?? 'start';
        }
        if ($baseline) {
            $a['dominant-baseline'] = ['top' => 'text-before-edge', 'middle' => 'central', 'bottom' => 'text-after-edge', 'alphabetic' => 'alphabetic', 'hanging' => 'hanging'][$baseline] ?? $baseline;
        }

        return $this->add('text', $a, [Fmt::jsString($str)]);
    }

    /**
     * @param string|array<int|string|array{text:mixed}> $content
     * @param array<string,mixed> $o
     */
    protected function textEl(string|array $content, array $o): array
    {
        $x = $o['x'] ?? 0;
        $y = $o['y'] ?? 0;
        $width = $o['width'] ?? null;
        $height = $o['height'] ?? null;
        $valign = $o['valign'] ?? null;
        $align = $o['align'] ?? null;
        unset($o['x'], $o['y'], $o['width'], $o['height'], $o['valign'], $o['align']);
        $a = array_merge(['x' => '0', 'y' => '0', 'white-space' => 'pre-line'], self::attrs($o));
        if ($width > 0) {
            $a['inline-size'] = Fmt::fmt($width);
        }
        if ($align) {
            $a['text-align'] = $align;
        }
        $el = new El('text', $a);
        foreach (is_array($content) ? $content : [$content] as $r) {
            if (is_string($r)) {
                $el->children[] = $r;
            } elseif (is_array($r)) {
                $text = $r['text'] ?? null;
                unset($r['text']);
                $el->children[] = new El('tspan', self::attrs($r), [Fmt::jsString($text)]);
            } else {
                $el->children[] = Fmt::jsString($r);
            }
        }

        return ['el' => $el, 'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height, 'valign' => $valign];
    }

    /**
     * Measure wrapped text without drawing. Returns { width, height, lines }.
     *
     * @param string|array<int|string|array{text:mixed}> $content
     * @param array<string,mixed> $o
     */
    public function measureText(string|array $content, array $o = []): array
    {
        $t = $this->textEl($content, $o);
        $r = $this->doc->layout->layoutText($t['el'], $this->style($t['el']), null);

        return ['width' => $r['width'], 'height' => $r['height'], 'lines' => $r['lines']];
    }

    /**
     * Wrapped text block. (x,y) is the TOP-left corner of the block, `width` the wrap width.
     * Optional `height` + `valign` (top|middle|bottom) position the text inside a box. `content`
     * may be a string (\n = line break) or an array of runs: ['plain ', ['text' => 'bold', 'bold' => true]].
     * Returns { el, x, y, width, height, bottom, lines }.
     *
     * @param string|array<int|string|array{text:mixed}> $content
     * @param array<string,mixed> $o
     */
    public function textBlock(string|array $content, array $o = []): array
    {
        $t = $this->textEl($content, $o);
        $el = $t['el'];
        $x = $t['x'];
        $y = $t['y'];
        $width = $t['width'];
        $height = $t['height'];
        $valign = $t['valign'];
        if (!($width > 0)) {
            throw new \RuntimeException('textBlock requires a positive width');
        }
        $st = $this->style($el);
        $r = $this->doc->layout->layoutText($el, $st, null); // measured with first baseline at y=0
        $top = $y;
        if ($height !== null && $valign) {
            $top = $y + ($valign === 'middle' ? ($height - $r['height']) / 2 : ($valign === 'bottom' ? $height - $r['height'] : 0));
        }
        $el->attrs['x'] = Fmt::fmt($x);
        $el->attrs['y'] = Fmt::fmt($top - $r['top']);
        $this->el->children[] = $el;

        return ['el' => $el, 'x' => $x, 'y' => $top, 'width' => $width, 'height' => $r['height'], 'bottom' => $top + $r['height'], 'lines' => $r['lines']];
    }

    // ---- images --------------------------------------------------------------------------------------

    /**
     * Place an image (PNG/JPEG bytes, data URI or file path). fit: contain | cover | fill. clip: 'circle' | radius number.
     *
     * @param string|array<int> $src
     * @param array<string,mixed> $o
     */
    public function image(string|array $src, float|int $x, float|int $y, float|int|null $w = null, float|int|null $h = null, array $o = []): El
    {
        $fit = $o['fit'] ?? 'contain';
        $clip = $o['clip'] ?? null;
        unset($o['fit'], $o['clip']);
        $href = self::toDataURI($src);
        if ($w === null || $h === null) {
            $s = self::imageSize($href);
            if ($s) {
                if ($w === null && $h === null) {
                    $w = $s['w'];
                    $h = $s['h'];
                } elseif ($h === null) {
                    $h = $w * $s['h'] / $s['w'];
                } else {
                    $w = $h * $s['w'] / $s['h'];
                }
            }
        }
        $a = array_merge(
            ['x' => Fmt::fmt($x), 'y' => Fmt::fmt($y), 'width' => Fmt::fmt($w ?? NAN), 'height' => Fmt::fmt($h ?? NAN), 'href' => $href,
                'preserveAspectRatio' => $fit === 'cover' ? 'xMidYMid slice' : ($fit === 'fill' ? 'none' : 'xMidYMid meet')],
            self::attrs($o)
        );
        if ($clip) {
            $id = $this->doc->uid('cp');
            $c = new El('clipPath', ['id' => $id]);
            if ($clip === 'circle') {
                $c->children[] = new El('circle', ['cx' => Fmt::fmt($x + $w / 2), 'cy' => Fmt::fmt($y + $h / 2), 'r' => Fmt::fmt(min($w, $h) / 2)]);
            } else {
                $c->children[] = new El('rect', ['x' => Fmt::fmt($x), 'y' => Fmt::fmt($y), 'width' => Fmt::fmt($w), 'height' => Fmt::fmt($h), 'rx' => Fmt::fmt($clip), 'ry' => Fmt::fmt($clip)]);
            }
            $this->defs()->children[] = $c;
            $a['clip-path'] = "url(#{$id})";
        }

        return $this->add('image', $a);
    }

    /** @param array<string,mixed> $opts */
    public function table(array $opts): array
    {
        return Table::draw($this, $opts);
    }
}
