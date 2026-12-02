<?php

declare(strict_types=1);

namespace Folio\Builder;

use Folio\Util\Fmt;

/**
 * Table drawing with measured row heights, flex column widths, zebra rows,
 * spans and pagination. Port of folio/src/table.js.
 */
final class Table
{
    /** @param array<string,mixed> $o */
    public static function draw(Canvas $cv, array $o): array
    {
        $x = $o['x'] ?? 0;
        $width = $o['width'];
        $columns = $o['columns'];
        $rows = $o['rows'] ?? [];
        $fontSize = $o['fontSize'] ?? 11;
        $padding = $o['padding'] ?? [6, 8];
        $header = $o['header'] ?? true;
        $headerStyle = $o['headerStyle'] ?? [];
        $zebra = $o['zebra'] ?? null;
        $border = $o['border'] ?? '#d9d9d9';
        $borderWidth = $o['borderWidth'] ?? 0.75;
        $vertical = $o['vertical'] ?? false;
        $outer = $o['outer'] ?? true;
        $minRowHeight = $o['minRowHeight'] ?? 0;
        $bottom = $o['bottom'] ?? null;
        $onOverflow = $o['onOverflow'] ?? null;
        $repeatHeader = $o['repeatHeader'] ?? true;
        $color = $o['color'] ?? null;
        $font = $o['font'] ?? null;
        $lineHeight = $o['lineHeight'] ?? null;
        $rowStyle = $o['rowStyle'] ?? [];

        if (is_array($padding)) {
            $pad = array_values($padding);
            $padV = (float) $pad[0];
            $padH = (float) ($pad[1] ?? NAN);
        } else {
            $padV = $padH = (float) $padding;
        }
        $fixed = array_map(fn ($c) => is_int($c['width'] ?? null) || is_float($c['width'] ?? null) ? $c['width'] : 0, $columns);
        $flex = array_map(function ($c) {
            if (is_int($c['width'] ?? null) || is_float($c['width'] ?? null)) {
                return 0;
            }
            $f = Fmt::parseFloat($c['width'] ?? '1');

            return ($f && !is_nan($f)) ? $f : 1;
        }, $columns);
        $flexSum = array_sum($flex);
        $unit = ($width - array_sum($fixed)) / ($flexSum ?: 1);
        $colW = array_map(fn ($c, $i) => ($fixed[$i] && !is_nan((float) $fixed[$i])) ? $fixed[$i] : $flex[$i] * $unit, $columns, array_keys($columns));
        $colX = [];
        $a = $x;
        foreach ($colW as $w) {
            $colX[] = $a;
            $a += $w;
        }
        $base = ['fontSize' => $fontSize]
            + ($color ? ['fill' => $color] : [])
            + ($font ? ['fontFamily' => $font] : [])
            + ($lineHeight ? ['lineHeight' => $lineHeight] : []);

        $target = $cv;
        $y = $o['y'];
        $segTop = $y;
        $onPage = 0;
        $startY = $y;

        $cellOpts = function (array $c, array $extra) use ($base): array {
            $st = array_merge($base, $c['style'] ?? [], $extra);
            if (($c['align'] ?? null) && !($st['align'] ?? null)) {
                $st['align'] = $c['align'];
            }

            return $st;
        };
        $norm = function ($v) {
            if (is_object($v)) {
                $v = get_object_vars($v);
            }

            return (is_array($v) && !array_is_list($v) && array_key_exists('text', $v)) ? $v : ['text' => $v];
        };
        $textOf = function (array $c, $row, int $i) use ($norm): array {
            if (is_array($row) && array_is_list($row)) {
                $v = $row[$i] ?? null;
            } elseif (is_array($row)) {
                $v = $row[$c['key'] ?? ''] ?? null;
            } elseif (is_string($row) && is_int($c['key'] ?? null)) {
                $v = $row[$c['key']] ?? null;
            } else {
                $v = null;
            }
            if (($c['format'] ?? null) && !(is_array($v) && !array_is_list($v) && array_key_exists('text', $v)) && !(is_object($v) && property_exists($v, 'text'))) {
                $v = ($c['format'])($v, $row);
            }
            $n = $norm($v);

            return array_merge($n, ['text' => $n['text'] === null ? '' : Fmt::jsString($n['text'])]);
        };
        $measure = function ($text, array $opts, $w) use (&$target): float {
            return $target->measureText($text, array_merge(['width' => $w], $opts))['height'];
        };

        $finishSegment = function ($endY) use (&$target, $vertical, $colX, $border, $borderWidth, $outer, $x, $width, &$segTop): void {
            if ($endY <= $segTop) {
                return;
            }
            if ($vertical) {
                for ($i = 1; $i < count($colX); $i++) {
                    $target->line($colX[$i], $segTop, $colX[$i], $endY, ['stroke' => $border, 'strokeWidth' => $borderWidth]);
                }
            }
            if ($outer) {
                $target->rect($x, $segTop, $width, $endY - $segTop, ['fill' => 'none', 'stroke' => $border, 'strokeWidth' => $borderWidth]);
            }
        };
        $drawRow = function (array $cells, $rowFill, $h, $span) use (&$target, &$y, &$onPage, $x, $width, $border, $borderWidth, $padV, $padH): void {
            if ($rowFill) {
                $target->rect($x, $y, $width, $h, ['fill' => $rowFill]);
            }
            foreach ($cells as $c) {
                $target->textBlock($c['text'], array_merge(['x' => $c['x'] + $padH, 'y' => $y + $padV, 'width' => $c['w'] - 2 * $padH, 'height' => $h - 2 * $padV, 'valign' => $c['valign'] ?? 'middle'], $c['opts']));
            }
            if ($border && !$span) {
                $target->line($x, $y + $h, $x + $width, $y + $h, ['stroke' => $border, 'strokeWidth' => $borderWidth]);
            }
            $y += $h;
            $onPage++;
        };
        $headerRow = function () use (&$drawRow, $measure, $columns, $colX, $colW, $cellOpts, $headerStyle, $minRowHeight, $padV, $padH): void {
            $hs = array_merge(['bold' => true, 'color' => '#ffffff'], $headerStyle);
            $fill = $hs['fill'] ?? '#222222';
            unset($hs['fill']);
            $cells = [];
            foreach ($columns as $i => $c) {
                $cells[] = ['text' => $c['title'] ?? '', 'x' => $colX[$i], 'w' => $colW[$i], 'opts' => $cellOpts($c, array_merge($hs, ['color' => $hs['color'] ?? null, 'align' => $c['headerAlign'] ?? $c['align'] ?? null]))];
            }
            $h = max($minRowHeight, ...array_map(fn ($c) => $measure($c['text'], $c['opts'], $c['w'] - 2 * $padH), $cells)) + 2 * $padV;
            $drawRow($cells, $fill, $h, true);
        };

        $hasHeader = $header && count(array_filter($columns, fn ($c) => !empty($c['title']))) > 0;
        if ($hasHeader) {
            $headerRow();
        }
        foreach ($rows as $ri => $row) {
            $isSpan = is_array($row) && array_key_exists('_span', $row);
            $rs = array_merge($rowStyle, (is_array($row) && is_array($row['_style'] ?? null)) ? $row['_style'] : []);
            if ($isSpan) {
                $cells = [['text' => Fmt::jsString($row['_span']), 'x' => $x, 'w' => $width, 'opts' => array_merge($base, ['bold' => true], $rs, ['align' => ($rs['align'] ?? null) ?: 'left'])]];
            } else {
                $cells = [];
                foreach ($columns as $i => $c) {
                    $t = $textOf($c, $row, $i);
                    $text = $t['text'];
                    $fill = $t['fill'] ?? null;
                    $valign = $t['valign'] ?? null;
                    unset($t['text'], $t['fill'], $t['valign']);
                    $cells[] = ['text' => $text, 'x' => $colX[$i], 'w' => $colW[$i], 'valign' => $valign, 'fill' => $fill, 'opts' => $cellOpts($c, array_merge($rs, $t))];
                }
            }
            $h = max($minRowHeight, ...array_map(fn ($c) => $measure($c['text'], $c['opts'], $c['w'] - 2 * $padH), $cells)) + 2 * $padV;
            $keep = $isSpan ? round($fontSize * 1.4 + 2 * $padV) : 0; // keep section headings with their first row
            if ($bottom !== null && $y + $h + $keep > $bottom && $onPage > ($hasHeader ? 1 : 0) && $onOverflow) {
                $finishSegment($y);
                $next = $onOverflow($target);
                $target = ($next['page'] ?? null) ?: $target;
                $y = $next['y'];
                $segTop = $y;
                $onPage = 0;
                if ($hasHeader && $repeatHeader) {
                    $headerRow();
                }
            }
            $fill = (is_array($row) ? ($row['_fill'] ?? null) : null) ?? ($zebra && $ri % 2 === 1 ? $zebra : null);
            // per-cell fills are painted over the row fill
            if (!$isSpan && count(array_filter($cells, fn ($c) => !empty($c['fill'])))) {
                if ($fill) {
                    $target->rect($x, $y, $width, $h, ['fill' => $fill]);
                }
                foreach ($cells as $c) {
                    if ($c['fill']) {
                        $target->rect($c['x'], $y, $c['w'], $h, ['fill' => $c['fill']]);
                    }
                }
                $drawRow($cells, null, $h, false);
            } else {
                $drawRow($cells, $fill, $h, $isSpan);
            }
        }
        $finishSegment($y);

        return ['page' => $target, 'y' => $y, 'bottom' => $y, 'height' => $y - $startY];
    }
}
