<?php

declare(strict_types=1);

namespace Folio;

use Folio\Builder\Page;
use Folio\Util\Fmt;

/**
 * Designer document model + the renderer that turns a declarative project
 * spec into a Folio document. A project is a plain array:
 *
 *   ['name' => ..., 'width' => w, 'height' => h, 'pages' => [
 *     ['id' => ..., 'background' => ['type' => 'solid', 'color' => '#fff'], 'elements' => [
 *       ['id' => ..., 'type' => 'rect', 'x' => .., 'y' => .., 'w' => .., 'h' => ..,
 *        'fill' => [...], 'stroke' => ['color' => .., 'width' => .., 'dash' => ..], ...],
 *     ]], 'data' => [...], 'fonts' => []]
 *
 * Element types: rect, ellipse, line, polygon, path, text, image, table.
 * Port of js/model.js.
 */
final class Spec
{
    public const PAGE_PRESETS = [
        'A4' => [793.7, 1122.5], 'A4 landscape' => [1122.5, 793.7], 'A5' => [559.4, 793.7],
        'A6' => [396.9, 559.4], 'Letter' => [816, 1056], 'Letter landscape' => [1056, 816],
        'ID card' => [324, 204], 'Business card' => [336, 192], 'Square 1080' => [1080, 1080],
        'Slide 16:9' => [1280, 720],
    ];

    private const NAMES = [
        'rect' => 'Rectangle', 'ellipse' => 'Ellipse', 'line' => 'Line', 'polygon' => 'Polygon',
        'path' => 'Path', 'text' => 'Text', 'image' => 'Image', 'table' => 'Table',
    ];

    public static function solid(string $color): array
    {
        return ['type' => 'solid', 'color' => $color];
    }

    public static function getPath(mixed $data, mixed $path): mixed
    {
        $cur = $data;
        preg_match_all('/([^.[\]]+)|\[(\d+)\]/', (string) $path, $m, PREG_SET_ORDER);
        foreach ($m as $mm) {
            if ($cur === null) {
                return null;
            }
            $k = (($mm[1] ?? '') !== '') ? $mm[1] : ($mm[2] ?? '');
            if (is_array($cur)) {
                $cur = $cur[$k] ?? null;
            } elseif (is_object($cur)) {
                $cur = $cur->{$k} ?? null;
            } else {
                return null;
            }
        }

        return $cur;
    }

    /** {{path | filter arg}} substitution (same dialect as Folio SVG templates). */
    public static function bindText(mixed $str, mixed $data): string
    {
        return preg_replace_callback(
            '/\{\{\s*([^}|]+?)\s*(?:\|\s*([^}]+?))?\s*\}\}/',
            function ($m) use ($data) {
                $v = self::getPath($data, trim($m[1]));
                if (isset($m[2]) && $m[2] !== '') {
                    foreach (explode('|', $m[2]) as $part) {
                        $bits = preg_split('/\s+/', trim($part)) ?: [];
                        $n = array_shift($bits) ?? '';
                        $v = Binder::applyFilter($n, $v ?? '', $bits);
                    }
                }

                return $v === null ? '' : Fmt::jsString($v);
            },
            (string) $str
        ) ?? '';
    }

    /** @param array<string,mixed> $over */
    public static function newElement(string $type, array $over = []): array
    {
        $base = self::elementDefaults($type);
        // Merge a nested `text` override instead of replacing the whole text
        // object, so callers can pass just { content, size } and keep the
        // rest (font, align, line height…). Mirrors JS newElement().
        $text = isset($base['text'], $over['text']) && is_array($base['text']) && is_array($over['text'])
            ? array_merge($base['text'], $over['text'])
            : null;
        $el = array_merge(
            ['id' => self::uid(), 'type' => $type, 'name' => self::NAMES[$type] ?? $type,
                'x' => 80, 'y' => 80, 'rotate' => 0, 'opacity' => 1, 'locked' => false, 'hidden' => false],
            $base,
            $over
        );
        if ($text !== null) {
            $el['text'] = $text;
        }

        return $el;
    }

    /** @return array<string,mixed> */
    private static function elementDefaults(string $type): array
    {
        return match ($type) {
            'rect' => ['w' => 220, 'h' => 130, 'fill' => self::solid('#4f46e5'), 'stroke' => null, 'radius' => 0],
            'ellipse' => ['w' => 160, 'h' => 160, 'fill' => self::solid('#f59e0b'), 'stroke' => null],
            'line' => ['w' => 240, 'h' => 0, 'fill' => null, 'stroke' => ['color' => '#111827', 'width' => 3, 'dash' => '']],
            'polygon' => ['w' => 160, 'h' => 160, 'fill' => self::solid('#10b981'), 'stroke' => null, 'sides' => 5, 'inner' => 1],
            'path' => ['w' => 120, 'h' => 120, 'd' => '', 'ow' => 120, 'oh' => 120, 'fill' => self::solid('#111827'), 'stroke' => null],
            'text' => ['w' => 320, 'h' => 40, 'autoH' => true, 'fill' => self::solid('#111827'),
                'text' => ['content' => 'Your text here', 'font' => 'Poppins', 'size' => 26, 'weight' => 400, 'italic' => false,
                    'align' => 'left', 'lineHeight' => 1.3, 'letterSpacing' => 0, 'transform' => 'none', 'underline' => false, 'valign' => 'top']],
            'image' => ['w' => 240, 'h' => 180, 'src' => null, 'fit' => 'contain', 'clip' => 0],
            'table' => ['w' => 480, 'h' => 120,
                'columns' => [
                    ['key' => 'a', 'title' => 'Item', 'width' => '2*', 'align' => 'left'],
                    ['key' => 'b', 'title' => 'Qty', 'width' => '60', 'align' => 'center'],
                    ['key' => 'c', 'title' => 'Price', 'width' => '80', 'align' => 'right'],
                ],
                'rows' => [['a' => 'First item', 'b' => '2', 'c' => '$10.00'], ['a' => 'Second item', 'b' => '1', 'c' => '$24.50']],
                'rowsKey' => '', 'font' => 'Poppins', 'fontSize' => 11, 'color' => '#111827',
                'headerFill' => '#1e293b', 'headerColor' => '#ffffff', 'zebra' => '#f3f4f6', 'border' => '#e5e7eb', 'padding' => 7],
            default => [],
        };
    }

    public static function newPage(string $bg = '#ffffff'): array
    {
        return ['id' => self::uid(), 'background' => self::solid($bg), 'elements' => []];
    }

    /** @param array<string,mixed> $over */
    public static function newProject(float $w = 793.7, float $h = 1122.5, array $over = []): array
    {
        return array_merge(
            ['name' => 'Untitled design', 'width' => $w, 'height' => $h, 'pages' => [self::newPage()],
                'data' => ['name' => 'Ada Lovelace', 'title' => 'Mathematician'], 'fonts' => [], 'assets' => []],
            $over
        );
    }

    public static function uid(): string
    {
        return substr(base_convert(bin2hex(random_bytes(5)), 16, 36), 0, 7);
    }

    public static function clone(mixed $o): mixed
    {
        return json_decode(json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'null', true);
    }

    public static function polyPoints(float|int $x, float|int $y, float|int $w, float|int $h, float|int $n, float|int $inner): array
    {
        $cx = $x + $w / 2;
        $cy = $y + $h / 2;
        $star = $inner < 0.999;
        $N = $star ? $n * 2 : $n;
        $pts = [];
        for ($i = 0; $i < $N; $i++) {
            $a = -M_PI / 2 + 2 * M_PI * $i / $N;
            $r = ($star && $i % 2) ? $inner : 1;
            $pts[] = [(float) Fmt::toFixed($cx + $w / 2 * $r * cos($a), 2), (float) Fmt::toFixed($cy + $h / 2 * $r * sin($a), 2)];
        }

        return $pts;
    }

    /** @return float[] */
    public static function dashArr(mixed $d): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', Fmt::jsString($d)) ?: [] as $part) {
            $n = Fmt::toNumber($part);
            if ($n > 0) {
                $out[] = $n;
            }
        }

        return $out;
    }

    /** Replay one captured pattern-tile shape onto the tile canvas. Mirrors JS drawTileItem(). */
    private static function drawTileItem(Builder\Canvas $t, array $item): void
    {
        $a = $item['attrs'] ?? [];
        $fill = !empty($a['fill']) && $a['fill'] !== 'none' ? $a['fill'] : 'none';
        $stroke = !empty($a['stroke']) && $a['stroke'] !== 'none' ? $a['stroke'] : null;
        $sw = isset($a['stroke-width']) ? (float) $a['stroke-width'] : null;
        $so = isset($a['stroke-opacity']) ? (float) $a['stroke-opacity'] : null;
        $o = ['fill' => $fill];
        if ($stroke !== null) {
            $o['stroke'] = $stroke;
        }
        if ($sw !== null) {
            $o['strokeWidth'] = $sw;
        }
        if ($so !== null) {
            $o['strokeOpacity'] = $so;
        }
        switch ($item['tag'] ?? '') {
            case 'path':
                $t->path($a['d'] ?? '', $o);
                break;
            case 'rect':
                $t->rect((float) ($a['x'] ?? 0), (float) ($a['y'] ?? 0), (float) ($a['width'] ?? 0), (float) ($a['height'] ?? 0), $o);
                break;
            case 'circle':
                $t->circle((float) ($a['cx'] ?? 0), (float) ($a['cy'] ?? 0), (float) ($a['r'] ?? 0), $o);
                break;
            case 'ellipse':
                $t->ellipse((float) ($a['cx'] ?? 0), (float) ($a['cy'] ?? 0), (float) ($a['rx'] ?? 0), (float) ($a['ry'] ?? 0), $o);
                break;
            case 'polygon':
                $raw = array_values(array_filter(array_map(fn ($v) => Fmt::toNumber($v), preg_split('/[\s,]+/', (string) ($a['points'] ?? '')) ?: []), fn ($n) => is_finite($n)));
                $pts = [];
                for ($i = 0; $i + 1 < count($raw); $i += 2) {
                    $pts[] = [$raw[$i], $raw[$i + 1]];
                }
                $t->polygon($pts, $o);
                break;
            case 'line':
                $t->line((float) ($a['x1'] ?? 0), (float) ($a['y1'] ?? 0), (float) ($a['x2'] ?? 0), (float) ($a['y2'] ?? 0), ['stroke' => $stroke ?? '#000', 'strokeWidth' => $sw ?? 1]);
                break;
            default:
                break;
        }
    }

    /** @param array<string,mixed>|null $pt */
    public static function paintOf(Builder\Canvas $c, ?array $pt): string
    {
        if (!$pt) {
            return 'none';
        }
        if (($pt['type'] ?? null) === 'solid') {
            return $pt['color'];
        }
        if (($pt['type'] ?? null) === 'pattern') {
            $items = $pt['items'] ?? [];

            return $c->pattern((float) ($pt['w'] ?? 0), (float) ($pt['h'] ?? 0), function (Builder\Canvas $t) use ($items): void {
                foreach ($items as $item) {
                    if (is_array($item)) {
                        self::drawTileItem($t, $item);
                    }
                }
            });
        }
        $stops = array_map(fn ($s) => [$s['o'], $s['c'], $s['a'] ?? 1], $pt['stops'] ?? []);
        if (($pt['type'] ?? null) === 'linear') {
            return $c->linearGradient($stops, ['angle' => $pt['angle'] ?? 180]);
        }
        if (($pt['type'] ?? null) === 'radial') {
            $o = [];
            if (isset($pt['cx'])) {
                $o['cx'] = $pt['cx'];
            }
            if (isset($pt['cy'])) {
                $o['cy'] = $pt['cy'];
            }
            if (isset($pt['r'])) {
                $o['r'] = $pt['r'];
            }

            return $c->radialGradient($stops, $o);
        }

        return $pt['color'] ?? 'none';
    }

    /**
     * Draw one element onto page `p`. Returns its measured {w,h} (plus
     * `page`/`bottom`/`paginated` when pagination moved it across pages).
     *
     * @param array<string,mixed> $e
     * @param array{opts?:array{preset:string,validation:string,pagination:string,onOverflow:string,missingFont:string},pageBottom?:float,onNewPage?:callable():array{page:Page,y:float}} $ctx
     */
    public static function drawElement(Page $p, array $e, mixed $data, bool $raw = false, array $ctx = []): array
    {
        $opts = $ctx['opts'] ?? $p->doc->docOptions ?? DocOptions::resolve();
        $doc = $p->doc;
        // Strict validation: numeric geometry and required fields. Lenient
        // coerces with a warning instead of throwing.
        foreach (['x', 'y', 'w', 'h'] as $f) {
            if (!array_key_exists($f, $e) || $e[$f] === null) {
                if ($opts['validation'] === 'strict') {
                    throw new \RuntimeException('Folio validation error: element \'' . ($e['id'] ?? '?') . '\' is missing required field "' . $f . '"');
                }
                $doc->addWarning('Folio validation warning: element \'' . ($e['id'] ?? '?') . '\' is missing "' . $f . '"; coerced to 0');
                $e[$f] = 0;
            } elseif (!is_numeric($e[$f])) {
                if ($opts['validation'] === 'strict') {
                    throw new \RuntimeException('Folio validation error: element \'' . ($e['id'] ?? '?') . '" field "' . $f . '" must be a number, got ' . gettype($e[$f]));
                }
                $doc->addWarning('Folio validation warning: element \'' . ($e['id'] ?? '?') . '" field "' . $f . '" is not a number; coerced to 0');
                $e[$f] = 0;
            }
        }
        $needG = self::truthy($e['rotate'] ?? null) || ($e['opacity'] ?? 1) < 1;
        $g = $needG ? $p->group(($e['opacity'] ?? 1) < 1 ? ['opacity' => $e['opacity']] : []) : $p;
        $st = [];
        if (self::truthy($e['stroke'] ?? null) && ($e['stroke']['width'] ?? 0) > 0) {
            $st = ['stroke' => $e['stroke']['color'], 'strokeWidth' => $e['stroke']['width']];
            $dash = self::dashArr($e['stroke']['dash'] ?? '');
            if (count($dash)) {
                $st['dash'] = self::dashArr($e['stroke']['dash'] ?? '');
            }
        }
        $h = $e['h'];
        switch ($e['type']) {
            case 'rect':
                $o = ['fill' => self::paintOf($g, $e['fill'] ?? null)];
                if (self::truthy($e['radius'] ?? null)) {
                    $o['radius'] = $e['radius'];
                }
                $g->rect($e['x'], $e['y'], $e['w'], $e['h'], $o + $st);
                break;
            case 'ellipse':
                $g->ellipse($e['x'] + $e['w'] / 2, $e['y'] + $e['h'] / 2, $e['w'] / 2, $e['h'] / 2, ['fill' => self::paintOf($g, $e['fill'] ?? null)] + $st);
                break;
            case 'line':
                $lo = ['stroke' => self::orDefault($e['stroke']['color'] ?? null, '#000'), 'strokeWidth' => self::orDefault($e['stroke']['width'] ?? null, 1)];
                $ldash = self::dashArr($e['stroke']['dash'] ?? '');
                if (count($ldash)) {
                    $lo['dash'] = self::dashArr($e['stroke']['dash'] ?? '');
                }
                $lo['strokeLinecap'] = 'round';
                $g->line($e['x'], $e['y'], $e['x'] + $e['w'], $e['y'], $lo);
                $h = 0;
                break;
            case 'polygon':
                if (!empty($e['points']) && is_array($e['points'])) {
                    // Custom shape from a template: explicit points, relative
                    // to the bbox origin, drawn inside a group that maps the
                    // stored bbox onto x/y/w/h. Mirrors JS drawElement.
                    $ig = $g->group(['transform' => 'translate(' . Fmt::fmt($e['x']) . ' ' . Fmt::fmt($e['y']) . ') scale(' . Fmt::fmt($e['w'] / ($e['ow'] ?: $e['w'])) . ' ' . Fmt::fmt($e['h'] / ($e['oh'] ?: $e['h'])) . ')']);
                    $ig->polygon($e['points'], ['fill' => self::paintOf($g, $e['fill'] ?? null), 'strokeLinejoin' => 'round'] + $st);
                } else {
                    $g->polygon(
                        self::polyPoints($e['x'], $e['y'], $e['w'], $e['h'], max(3, Fmt::toInt32($e['sides'] ?? 0)), $e['inner'] ?? 1),
                        ['fill' => self::paintOf($g, $e['fill'] ?? null), 'strokeLinejoin' => 'round'] + $st
                    );
                }
                break;
            case 'path':
                // Freeform path: `d` stays in original coordinates; the group
                // maps the stored bbox (ow/oh) onto x/y/w/h, so the path
                // scales with its box. Mirrors JS drawElement.
                $ig = $g->group(['transform' => 'translate(' . Fmt::fmt($e['x']) . ' ' . Fmt::fmt($e['y']) . ') scale(' . Fmt::fmt($e['w'] / ($e['ow'] ?: $e['w'])) . ' ' . Fmt::fmt($e['h'] / ($e['oh'] ?: $e['h'])) . ')']);
                $ig->path($e['d'] ?? '', ['fill' => self::paintOf($g, $e['fill'] ?? null)] + $st);
                break;
            case 'text':
                $t = $e['text'] ?? null;
                if (!is_array($t) || !array_key_exists('content', $t) || $t['content'] === null) {
                    if ($opts['validation'] === 'strict') {
                        throw new \RuntimeException('Folio validation error: text element \'' . ($e['id'] ?? '?') . '\' is missing required field "text.content"');
                    }
                    $doc->addWarning('Folio validation warning: text element \'' . ($e['id'] ?? '?') . '\' is missing "text.content"; rendered empty');
                    $t = is_array($t) ? $t : [];
                    $t['content'] = '';
                }
                $content = $raw ? $t['content'] : self::bindText($t['content'], $data);
                // Fill any text fields the spec omitted with the element
                // defaults (a hand-written spec may only set content/size).
                $t += ['font' => 'Poppins', 'size' => 26, 'weight' => 400, 'italic' => false,
                    'align' => 'left', 'lineHeight' => 1.3, 'letterSpacing' => 0, 'transform' => 'none',
                    'underline' => false, 'valign' => 'top'];
                $to = ['x' => $e['x'], 'y' => $e['y'], 'width' => max(8, $e['w'])];
                if (!self::truthy($e['autoH'] ?? null)) {
                    $to['height'] = $e['h'];
                    $to['valign'] = $t['valign'];
                }
                $to += ['align' => $t['align'], 'font' => $t['font'], 'size' => $t['size'], 'weight' => $t['weight'],
                    'italic' => $t['italic'], 'color' => self::paintOf($g, $e['fill'] ?? null),
                    'lineHeight' => $t['lineHeight'], 'letterSpacing' => $t['letterSpacing']];
                if (($t['transform'] ?? 'none') !== 'none') {
                    $to['textTransform'] = $t['transform'];
                }
                $to['underline'] = $t['underline'];
                // Auto-pagination: a text block taller than the page splits
                // across pages (line-chunked); one that merely starts too low
                // is drawn whole and moved by buildDoc.
                $pageBottom = $ctx['pageBottom'] ?? null;
                if ($opts['pagination'] === 'auto' && self::truthy($e['autoH'] ?? null) && !$needG && $pageBottom !== null && isset($ctx['onNewPage'])) {
                    $full = $g->measureText($content, $to)['height'];
                    if ($full > $pageBottom && $full > $pageBottom - (float) $e['y']) {
                        $split = self::drawSplitText($p, $e, $content, $to, $pageBottom, $ctx['onNewPage']);
                        if ($split !== null) {
                            $h = $split['totalHeight'];

                            return ['w' => $e['w'], 'h' => $h, 'page' => $split['page'], 'bottom' => $split['bottom'], 'paginated' => true];
                        }
                    }
                }
                $r = $g->textBlock($content, $to);
                $h = self::truthy($e['autoH'] ?? null) ? $r['height'] : $e['h'];
                break;
            case 'image':
                $src = $e['src'] ?? null;
                if (self::truthy($src) && preg_match('/^\{\{/', (string) $src)) {
                    $src = $raw ? null : self::bindText($src, $data);
                }
                if (self::truthy($src)) {
                    $clip = $e['clip'] ?? null;
                    $g->image($src, $e['x'], $e['y'], $e['w'], $e['h'], ['fit' => $e['fit'],
                        'clip' => $clip === 'circle' ? 'circle' : (Fmt::toNumber($clip) > 0 ? Fmt::toNumber($clip) : null)]);
                }
                break;
            case 'table':
                $trows = self::truthy($e['rowsKey'] ?? null) ? self::orDefault(self::getPath($data, $e['rowsKey']), []) : ($e['rows'] ?? []);
                $tableOpts = ['x' => $e['x'], 'y' => $e['y'], 'width' => $e['w'], 'rows' => is_array($trows) ? $trows : [],
                    'columns' => array_map(function ($c) {
                        $w = $c['width'] ?? null;

                        return ['key' => $c['key'], 'title' => $c['title'], 'align' => $c['align'],
                            'width' => preg_match('/^\d+(\.\d+)?$/', Fmt::jsString($w)) ? Fmt::toNumber($w) : self::orDefault($w, '1*')];
                    }, $e['columns']),
                    'font' => $e['font'], 'fontSize' => $e['fontSize'], 'color' => $e['color'],
                    'padding' => [$e['padding'], $e['padding'] + 3],
                    'headerStyle' => ['fill' => $e['headerFill'], 'color' => $e['headerColor']],
                    'zebra' => self::orDefault($e['zebra'] ?? null, null), 'border' => $e['border']];
                // Auto-pagination: tables continue onto new pages (header
                // repeats) instead of running off the bottom.
                if ($opts['pagination'] === 'auto' && isset($ctx['pageBottom'], $ctx['onNewPage'])) {
                    $tableOpts['bottom'] = $ctx['pageBottom'];
                    $tableOpts['onOverflow'] = $ctx['onNewPage'];
                }
                $r = $g->table($tableOpts);
                $h = $r['height'];
                $tablePage = $r['page'] ?? $g;
                if ($tablePage !== $g) {
                    return ['w' => $e['w'], 'h' => $h, 'page' => $tablePage, 'bottom' => $r['bottom'], 'paginated' => true];
                }
                break;
        }
        if (self::truthy($e['rotate'] ?? null)) {
            $g->el->attrs['transform'] = 'rotate(' . Fmt::jsString($e['rotate']) . ' ' . Fmt::str((float) Fmt::toFixed($e['x'] + $e['w'] / 2, 2)) . ' ' . Fmt::str((float) Fmt::toFixed($e['y'] + $h / 2, 2)) . ')';
        }

        return ['w' => $e['w'], 'h' => $h, 'bottom' => (float) $e['y'] + (float) $h];
    }

    /**
     * Split a text block taller than one page into line-chunks drawn across
     * successive pages. Words are accumulated greedily and each chunk is
     * measured with the real layout, so a chunk only breaks where the text
     * actually wraps. Returns null when splitting is not possible (the
     * caller then falls back to the move / onOverflow handling).
     *
     * @param array<string,mixed> $e
     * @param array<string,mixed> $to textBlock options (x, y, width, …)
     * @param callable():array{page:Page,y:float} $onNewPage
     * @return array{page:Page,bottom:float,totalHeight:float}|null
     */
    private static function drawSplitText(Page $p, array $e, string $content, array $to, float $pageBottom, callable $onNewPage): ?array
    {
        $measure = fn (string $text): float => $p->measureText($text, $to)['height'];
        $chunks = [];
        $cur = '';
        $flush = function () use (&$cur, &$chunks): void {
            if ($cur !== '') {
                $chunks[] = $cur;
                $cur = '';
            }
        };
        foreach (explode("\n", $content) as $para) {
            if ($para === '') {
                $flush();
                continue;
            }
            foreach (preg_split('/\s+/', $para) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                $try = $cur === '' ? $word : $cur . ' ' . $word;
                if ($cur !== '' && $measure($try) > $pageBottom) {
                    // The chunk is full only if it already spans more than
                    // one line; a single long line is kept whole.
                    $flush();
                    $cur = $word;
                } else {
                    $cur = $try;
                }
            }
            $flush();
        }
        if (count($chunks) < 2) {
            return null;
        }
        $total = 0.0;
        $page = $p;
        $y = (float) $e['y'];
        $limit = $pageBottom - $y;
        foreach ($chunks as $chunk) {
            $ch = $measure($chunk);
            if ($ch > $limit && $total > 0) {
                $next = $onNewPage();
                $page = $next['page'];
                $y = (float) $next['y'];
                $limit = $pageBottom - $y;
            } elseif ($ch > $limit && $total === 0) {
                // First chunk alone is taller than the remaining space:
                // it still fits a fresh page, so move it there whole.
                $next = $onNewPage();
                $page = $next['page'];
                $y = (float) $next['y'];
                $limit = $pageBottom - $y;
            }
            $r = $page->textBlock($chunk, array_merge($to, ['x' => $e['x'], 'y' => $y]));
            $total += $r['height'];
            $y = $r['bottom'];
            $limit = $pageBottom - $y;
        }

        return ['page' => $page, 'bottom' => $y, 'totalHeight' => $total];
    }

    /** JS truthiness (note: unlike PHP, the string '0' is truthy). */
    private static function truthy(mixed $v): bool
    {
        return !($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '' || (is_float($v) && is_nan($v)));
    }

    /** JS `a || b` default. */
    private static function orDefault(mixed $v, mixed $dflt): mixed
    {
        return self::truthy($v) ? $v : $dflt;
    }

    /**
     * Build a Folio document from a project. raw=true keeps {{placeholders}} in text (for SVG template export).
     *
     * Document options (see DocOptions): pass `preset` ('strict' | 'lenient' |
     * 'single-page' | 'draft') or the individual `validation`, `pagination`,
     * `onOverflow`, `missingFont` options. Any explicitly passed option
     * overrides the preset. With pagination 'auto' (the default), content
     * overflowing a page continues onto a new page: tables paginate (header
     * repeats), text blocks taller than a page split across pages, and other
     * elements move whole to the next page. With pagination 'off', overflow
     * is governed by `onOverflow` ('error' | 'warn' | 'clip').
     *
     * @param array<string,mixed> $P
     * @param array{raw?:bool,fontRegistry?:Font\Registry,defaultFonts?:bool,preset?:string,validation?:string,pagination?:string,onOverflow?:string,missingFont?:string} $o
     * @return array{doc:Folio,measured:array<string,array{w:float,h:float}>,warnings:string[],overflowed:bool}
     */
    public static function buildDoc(array $P, mixed $data, array $o = []): array
    {
        $raw = $o['raw'] ?? false;
        $opts = DocOptions::resolve($o);
        $warnings = [];
        $data = DocOptions::scanData($data, $opts['validation'], $warnings);
        $doc = new Folio(['size' => [$P['width'], $P['height']], 'margin' => 0, 'title' => $P['name'],
            'fontRegistry' => $o['fontRegistry'] ?? new Font\Registry(),
            'preset' => $opts['preset'], 'validation' => $opts['validation'], 'pagination' => $opts['pagination'],
            'onOverflow' => $opts['onOverflow'], 'missingFont' => $opts['missingFont']]);
        if (!empty($o['defaultFonts'])) {
            $doc->useDefaultFonts();
        }
        $doc->warnings = [...$doc->warnings, ...$warnings];
        $pageHeight = (float) $P['height'];
        $measured = [];
        foreach ($P['pages'] as $pg) {
            $p = $doc->addPage();
            $current = $p;
            $paintBg = function () use ($doc, $pg, &$current): void {
                if (self::truthy($pg['background'] ?? null)) {
                    $current->background(self::paintOf($current, $pg['background']));
                }
            };
            $paintBg();
            // Creates the next page (same background) and returns it in the
            // shape Table::draw's onOverflow expects.
            $onNewPage = function () use ($doc, $paintBg, &$current): array {
                $current = $doc->addPage();
                $paintBg();

                return ['page' => $current, 'y' => 0];
            };
            foreach ($pg['elements'] as $e) {
                if (self::truthy($e['hidden'] ?? null)) {
                    continue;
                }
                $ctx = ['opts' => $opts, 'pageBottom' => $pageHeight, 'onNewPage' => $onNewPage];
                $drawOn = $current;
                $before = $drawOn->main !== null ? count($drawOn->main->el->children) : 0;
                $r = self::drawElement($drawOn, $e, $data, $raw, $ctx);
                if (isset($r['page']) && $r['page'] instanceof Page) {
                    $current = $r['page'];
                }
                $bottom = $r['bottom'] ?? ((float) ($e['y'] ?? 0) + (float) ($r['h'] ?? 0));
                if ($bottom > $pageHeight && !($r['paginated'] ?? false)) {
                    $h = (float) ($r['h'] ?? 0);
                    $label = 'element \'' . ($e['id'] ?? '?') . '\' (' . ($e['type'] ?? '?') . ') at y=' . ($e['y'] ?? 0) . ' with height ' . $h . ' exceeds page height ' . $pageHeight;
                    if ($opts['pagination'] === 'auto' && $h <= $pageHeight && ($e['type'] ?? '') !== 'table') {
                        // Move the whole element to a fresh page: undo the
                        // draw on this page, then redraw at the top.
                        if ($drawOn->main !== null) {
                            array_splice($drawOn->main->el->children, $before);
                        }
                        $current = $doc->addPage();
                        $paintBg();
                        $e2 = $e;
                        $e2['y'] = 0;
                        $r = self::drawElement($current, $e2, $data, $raw, $ctx);
                        if (isset($r['page']) && $r['page'] instanceof Page) {
                            $current = $r['page'];
                        }
                        $bottom = $r['bottom'] ?? (float) ($r['h'] ?? 0);
                        if ($bottom > $pageHeight && !($r['paginated'] ?? false)) {
                            // Still does not fit: a single unbreakable element
                            // taller than a page — onOverflow applies even
                            // with pagination on.
                            DocOptions::handleOverflow($opts['onOverflow'], $label, $doc->warnings, [$doc, 'markOverflowed']);
                        }
                    } else {
                        DocOptions::handleOverflow($opts['onOverflow'], $label, $doc->warnings, [$doc, 'markOverflowed']);
                    }
                }
                $measured[$e['id']] = ['w' => $e['w'], 'h' => $r['h']];
            }
        }

        return ['doc' => $doc, 'measured' => $measured, 'warnings' => $doc->warnings(), 'overflowed' => $doc->isOverflowed()];
    }
}
