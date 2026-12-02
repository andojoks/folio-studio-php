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
 * Element types: rect, ellipse, line, polygon, text, image, table.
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
        'text' => 'Text', 'image' => 'Image', 'table' => 'Table',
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
        return array_merge(
            ['id' => self::uid(), 'type' => $type, 'name' => self::NAMES[$type] ?? $type,
                'x' => 80, 'y' => 80, 'rotate' => 0, 'opacity' => 1, 'locked' => false, 'hidden' => false],
            self::elementDefaults($type),
            $over
        );
    }

    /** @return array<string,mixed> */
    private static function elementDefaults(string $type): array
    {
        return match ($type) {
            'rect' => ['w' => 220, 'h' => 130, 'fill' => self::solid('#4f46e5'), 'stroke' => null, 'radius' => 0],
            'ellipse' => ['w' => 160, 'h' => 160, 'fill' => self::solid('#f59e0b'), 'stroke' => null],
            'line' => ['w' => 240, 'h' => 0, 'fill' => null, 'stroke' => ['color' => '#111827', 'width' => 3, 'dash' => '']],
            'polygon' => ['w' => 160, 'h' => 160, 'fill' => self::solid('#10b981'), 'stroke' => null, 'sides' => 5, 'inner' => 1],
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
                'data' => ['name' => 'Ada Lovelace', 'title' => 'Mathematician'], 'fonts' => []],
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

    /** @param array<string,mixed>|null $pt */
    public static function paintOf(Builder\Canvas $c, ?array $pt): string
    {
        if (!$pt) {
            return 'none';
        }
        if (($pt['type'] ?? null) === 'solid') {
            return $pt['color'];
        }
        $stops = array_map(fn ($s) => [$s['o'], $s['c'], $s['a'] ?? 1], $pt['stops']);

        return ($pt['type'] ?? null) === 'linear'
            ? $c->linearGradient($stops, ['angle' => $pt['angle'] ?? 180])
            : $c->radialGradient($stops, []);
    }

    /**
     * Draw one element onto page `p`. Returns its measured {w,h}.
     *
     * @param array<string,mixed> $e
     */
    public static function drawElement(Page $p, array $e, mixed $data, bool $raw = false): array
    {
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
                $g->polygon(
                    self::polyPoints($e['x'], $e['y'], $e['w'], $e['h'], max(3, Fmt::toInt32($e['sides'] ?? 0)), $e['inner'] ?? 1),
                    ['fill' => self::paintOf($g, $e['fill'] ?? null), 'strokeLinejoin' => 'round'] + $st
                );
                break;
            case 'text':
                $t = $e['text'];
                $content = $raw ? $t['content'] : self::bindText($t['content'], $data);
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
                $r = $g->table(['x' => $e['x'], 'y' => $e['y'], 'width' => $e['w'], 'rows' => is_array($trows) ? $trows : [],
                    'columns' => array_map(function ($c) {
                        $w = $c['width'] ?? null;

                        return ['key' => $c['key'], 'title' => $c['title'], 'align' => $c['align'],
                            'width' => preg_match('/^\d+(\.\d+)?$/', Fmt::jsString($w)) ? Fmt::toNumber($w) : self::orDefault($w, '1*')];
                    }, $e['columns']),
                    'font' => $e['font'], 'fontSize' => $e['fontSize'], 'color' => $e['color'],
                    'padding' => [$e['padding'], $e['padding'] + 3],
                    'headerStyle' => ['fill' => $e['headerFill'], 'color' => $e['headerColor']],
                    'zebra' => self::orDefault($e['zebra'] ?? null, null), 'border' => $e['border']]);
                $h = $r['height'];
                break;
        }
        if (self::truthy($e['rotate'] ?? null)) {
            $g->el->attrs['transform'] = 'rotate(' . Fmt::jsString($e['rotate']) . ' ' . Fmt::str((float) Fmt::toFixed($e['x'] + $e['w'] / 2, 2)) . ' ' . Fmt::str((float) Fmt::toFixed($e['y'] + $h / 2, 2)) . ')';
        }

        return ['w' => $e['w'], 'h' => $h];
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
     * @param array<string,mixed> $P
     * @param array{raw?:bool,fontRegistry?:Font\Registry,defaultFonts?:bool} $o
     * @return array{doc:Folio,measured:array<string,array{w:float,h:float}>}
     */
    public static function buildDoc(array $P, mixed $data, array $o = []): array
    {
        $raw = $o['raw'] ?? false;
        $doc = new Folio(['size' => [$P['width'], $P['height']], 'margin' => 0, 'title' => $P['name'],
            'fontRegistry' => $o['fontRegistry'] ?? new Font\Registry()]);
        if (!empty($o['defaultFonts'])) {
            $doc->useDefaultFonts();
        }
        $measured = [];
        foreach ($P['pages'] as $pg) {
            $p = $doc->addPage();
            if (self::truthy($pg['background'] ?? null)) {
                $p->background(self::paintOf($p, $pg['background']));
            }
            foreach ($pg['elements'] as $e) {
                if (!self::truthy($e['hidden'] ?? null)) {
                    $measured[$e['id']] = self::drawElement($p, $e, $data, $raw);
                }
            }
        }

        return ['doc' => $doc, 'measured' => $measured];
    }
}
