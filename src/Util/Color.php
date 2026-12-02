<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * CSS color parsing -> ['r'=>..,'g'=>..,'b'=>..,'a'=>..] (r,g,b 0..255, a 0..1).
 * Returns null for "none". Port of folio/src/util/color.js.
 */
final class Color
{
    private const NAMED = [
        'black' => '000000', 'white' => 'ffffff', 'red' => 'ff0000', 'green' => '008000',
        'blue' => '0000ff', 'yellow' => 'ffff00', 'cyan' => '00ffff', 'aqua' => '00ffff',
        'magenta' => 'ff00ff', 'fuchsia' => 'ff00ff', 'gray' => '808080', 'grey' => '808080',
        'silver' => 'c0c0c0', 'maroon' => '800000', 'olive' => '808000', 'lime' => '00ff00',
        'teal' => '008080', 'navy' => '000080', 'purple' => '800080', 'orange' => 'ffa500',
        'gold' => 'ffd700', 'pink' => 'ffc0cb', 'brown' => 'a52a2a', 'crimson' => 'dc143c',
        'indigo' => '4b0082', 'ivory' => 'fffff0', 'beige' => 'f5f5dc', 'tan' => 'd2b48c',
        'khaki' => 'f0e68c', 'salmon' => 'fa8072', 'coral' => 'ff7f50', 'tomato' => 'ff6347',
        'orchid' => 'da70d6', 'violet' => 'ee82ee', 'plum' => 'dda0dd', 'turquoise' => '40e0d0',
        'skyblue' => '87ceeb', 'steelblue' => '4682b4', 'royalblue' => '4169e1',
        'dodgerblue' => '1e90ff', 'slategray' => '708090', 'slategrey' => '708090',
        'lightgray' => 'd3d3d3', 'lightgrey' => 'd3d3d3', 'darkgray' => 'a9a9a9',
        'darkgrey' => 'a9a9a9', 'dimgray' => '696969', 'whitesmoke' => 'f5f5f5',
        'gainsboro' => 'dcdcdc', 'darkred' => '8b0000', 'darkgreen' => '006400',
        'darkblue' => '00008b', 'midnightblue' => '191970', 'forestgreen' => '228b22',
        'seagreen' => '2e8b57', 'goldenrod' => 'daa520', 'darkgoldenrod' => 'b8860b',
        'chocolate' => 'd2691e', 'sienna' => 'a0522d', 'firebrick' => 'b22222',
        'linen' => 'faf0e6', 'lavender' => 'e6e6fa', 'mintcream' => 'f5fffa',
        'snow' => 'fffafa', 'cornsilk' => 'fff8dc', 'wheat' => 'f5deb3',
        'burlywood' => 'deb887', 'peru' => 'cd853f', 'darkorange' => 'ff8c00',
        'lightyellow' => 'ffffe0', 'lightblue' => 'add8e6', 'lightgreen' => '90ee90',
        'lightpink' => 'ffb6c1', 'hotpink' => 'ff69b4', 'deeppink' => 'ff1493',
        'darkviolet' => '9400d3', 'rebeccapurple' => '663399', 'aliceblue' => 'f0f8ff',
        'ghostwhite' => 'f8f8ff', 'honeydew' => 'f0fff0', 'azure' => 'f0ffff',
        'oldlace' => 'fdf5e6', 'seashell' => 'fff5ee', 'papayawhip' => 'ffefd5',
        'bisque' => 'ffe4c4', 'moccasin' => 'ffe4b5', 'navajowhite' => 'ffdead',
        'palegoldenrod' => 'eee8aa', 'saddlebrown' => '8b4513', 'rosybrown' => 'bc8f8f',
        'indianred' => 'cd5c5c', 'darkslategray' => '2f4f4f', 'darkslategrey' => '2f4f4f',
        'cadetblue' => '5f9ea0', 'cornflowerblue' => '6495ed', 'mediumseagreen' => '3cb371',
        'limegreen' => '32cd32', 'springgreen' => '00ff7f', 'chartreuse' => '7fff00',
        'olivedrab' => '6b8e23', 'darkolivegreen' => '556b2f', 'darkcyan' => '008b8b',
        'darkmagenta' => '8b008b',
    ];

    private static function clamp255(float $v): int
    {
        return max(0, min(255, (int) round($v)));
    }

    /**
     * @return array{r:int,g:int,b:int,a:float}|null
     */
    public static function parse(mixed $str): ?array
    {
        if ($str === null) {
            return null;
        }
        $str = strtolower(trim((string) $str));
        if ($str === '' || $str === 'none') {
            return null;
        }
        if ($str === 'transparent') {
            return ['r' => 0, 'g' => 0, 'b' => 0, 'a' => 0];
        }
        if (isset(self::NAMED[$str])) {
            $str = '#' . self::NAMED[$str];
        }
        if (str_starts_with($str, '#')) {
            $h = substr($str, 1);
            if (strlen($h) === 3 || strlen($h) === 4) {
                $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2] . (strlen($h) === 4 ? $h[3] . $h[3] : '');
            }
            if (strlen($h) !== 6 && strlen($h) !== 8) {
                return null;
            }
            if (!ctype_xdigit($h)) {
                return null;
            }
            $n = hexdec($h);
            if (strlen($h) === 6) {
                return ['r' => ($n >> 16) & 255, 'g' => ($n >> 8) & 255, 'b' => $n & 255, 'a' => 1];
            }

            return [
                'r' => ($n >> 24) & 255, 'g' => ($n >> 16) & 255,
                'b' => ($n >> 8) & 255, 'a' => ($n & 255) / 255,
            ];
        }
        if (preg_match('/^(rgba?|hsla?)\(([^)]+)\)$/', $str, $m)) {
            $p = preg_split('/[\s,\/]+/', $m[2], -1, PREG_SPLIT_NO_EMPTY);
            $p = array_values($p ?: []);
            $pct = function (string $v, float $full): float {
                return str_ends_with($v, '%') ? ((float) $v) / 100 * $full : (float) $v;
            };
            $alpha = isset($p[3]) ? max(0, min(1, $pct($p[3], 1))) : 1;
            if (str_starts_with($m[1], 'rgb')) {
                return [
                    'r' => self::clamp255($pct($p[0] ?? '0', 255)),
                    'g' => self::clamp255($pct($p[1] ?? '0', 255)),
                    'b' => self::clamp255($pct($p[2] ?? '0', 255)),
                    'a' => $alpha,
                ];
            }
            // Mirror JS modulo on the float (keeps fractional hues).
            $h = fmod((float) ($p[0] ?? 0), 360);
            if ($h < 0) {
                $h += 360;
            }
            $sat = ((float) ($p[1] ?? 0)) / 100;
            $lig = ((float) ($p[2] ?? 0)) / 100;
            $f = function (float $n) use ($h, $sat, $lig): float {
                $k = fmod($n + $h / 30, 12);
                $a = $sat * min($lig, 1 - $lig);

                return $lig - $a * max(-1, min($k - 3, 9 - $k, 1));
            };

            return [
                'r' => self::clamp255($f(0) * 255),
                'g' => self::clamp255($f(8) * 255),
                'b' => self::clamp255($f(4) * 255),
                'a' => $alpha,
            ];
        }

        return null;
    }

    /** @param array{r:int,g:int,b:int} $c */
    public static function toHex(array $c): string
    {
        return '#' . sprintf('%02x%02x%02x', $c['r'], $c['g'], $c['b']);
    }
}
