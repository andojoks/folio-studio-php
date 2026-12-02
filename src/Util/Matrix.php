<?php

declare(strict_types=1);

namespace Folio\Util;

/**
 * 2D affine matrices as [a b c d e f], same convention as SVG matrix(a,b,c,d,e,f).
 * Port of folio/src/util/matrix.js.
 */
final class Matrix
{
    public const IDENTITY = [1, 0, 0, 1, 0, 0];

    /** @param float[] $m @param float[] $n @return float[] */
    public static function mul(array $m, array $n): array
    {
        return [
            $m[0] * $n[0] + $m[2] * $n[1],
            $m[1] * $n[0] + $m[3] * $n[1],
            $m[0] * $n[2] + $m[2] * $n[3],
            $m[1] * $n[2] + $m[3] * $n[3],
            $m[0] * $n[4] + $m[2] * $n[5] + $m[4],
            $m[1] * $n[4] + $m[3] * $n[5] + $m[5],
        ];
    }

    /** @return float[] */
    public static function translate(float $x, float $y = 0): array
    {
        return [1, 0, 0, 1, $x, $y];
    }

    /** @return float[] */
    public static function scale(float $x, ?float $y = null): array
    {
        $y = $y ?? $x;

        return [$x, 0, 0, $y, 0, 0];
    }

    /** @return float[] */
    public static function rotate(float $deg, float $cx = 0, float $cy = 0): array
    {
        $r = $deg * M_PI / 180;
        $c = cos($r);
        $s = sin($r);
        $m = [$c, $s, -$s, $c, 0, 0];

        return ($cx || $cy)
            ? self::mul(self::mul(self::translate($cx, $cy), $m), self::translate(-$cx, -$cy))
            : $m;
    }

    /** @return float[] */
    public static function skewX(float $deg): array
    {
        return [1, 0, tan($deg * M_PI / 180), 1, 0, 0];
    }

    /** @return float[] */
    public static function skewY(float $deg): array
    {
        return [1, tan($deg * M_PI / 180), 0, 1, 0, 0];
    }

    /** @param float[] $m @return float[] */
    public static function inverse(array $m): array
    {
        $det = $m[0] * $m[3] - $m[1] * $m[2];
        if (!$det) {
            return [1, 0, 0, 1, 0, 0];
        }

        return [
            $m[3] / $det, -$m[1] / $det, -$m[2] / $det, $m[0] / $det,
            ($m[2] * $m[5] - $m[3] * $m[4]) / $det,
            ($m[1] * $m[4] - $m[0] * $m[5]) / $det,
        ];
    }

    /** @param float[] $m @return float[] */
    public static function apply(array $m, float $x, float $y): array
    {
        return [$m[0] * $x + $m[2] * $y + $m[4], $m[1] * $x + $m[3] * $y + $m[5]];
    }

    /** @param float[] $m */
    public static function isIdentity(array $m): bool
    {
        // Loose comparison mirrors JS `===` on numbers (1.0 === 1).
        // phpcs:ignore
        return $m[0] == 1 && $m[1] == 0 && $m[2] == 0 && $m[3] == 1 && $m[4] == 0 && $m[5] == 0;
    }

    /**
     * Bounding box [x0,y0,x1,y1] of a transformed box.
     *
     * @param float[] $m
     * @param float[] $b
     * @return float[]
     */
    public static function transformBox(array $m, array $b): array
    {
        $pts = [
            self::apply($m, (float) $b[0], (float) $b[1]),
            self::apply($m, (float) $b[2], (float) $b[1]),
            self::apply($m, (float) $b[2], (float) $b[3]),
            self::apply($m, (float) $b[0], (float) $b[3]),
        ];

        return [
            min($pts[0][0], $pts[1][0], $pts[2][0], $pts[3][0]),
            min($pts[0][1], $pts[1][1], $pts[2][1], $pts[3][1]),
            max($pts[0][0], $pts[1][0], $pts[2][0], $pts[3][0]),
            max($pts[0][1], $pts[1][1], $pts[2][1], $pts[3][1]),
        ];
    }

    /**
     * Parse an SVG transform list ("translate(10 20) rotate(45)") into one matrix.
     *
     * @return float[]
     */
    public static function parseTransform(?string $str): array
    {
        $m = [1, 0, 0, 1, 0, 0];
        if (!$str) {
            return $m;
        }
        if (!preg_match_all('/(matrix|translate|scale|rotate|skewX|skewY)\s*\(([^)]*)\)/', $str, $mm, PREG_SET_ORDER)) {
            return $m;
        }
        foreach ($mm as $t) {
            $parts = preg_split('/[\s,]+/', trim($t[2]), -1, PREG_SPLIT_NO_EMPTY);
            $a = array_map('floatval', $parts ?: []);
            // Mirror JS Number(): non-numeric -> 0 via || fallbacks below; NaN -> falsy.
            $a = array_map(fn ($v, $i) => is_numeric($parts[$i] ?? '') ? $v : NAN, $a, array_keys($a));
            $num = function (int $i) use ($a): float {
                $v = $a[$i] ?? NAN;
                return (is_nan($v) || $v == 0) ? 0.0 : (float) $v;
            };
            switch ($t[1]) {
                case 'matrix':
                    $n = count($a) === 6 ? array_values($a) : self::IDENTITY;
                    break;
                case 'translate':
                    $n = self::translate($num(0), $num(1));
                    break;
                case 'scale':
                    $s0 = ($a[0] ?? NAN);
                    $s0 = is_nan($s0) ? 1.0 : (float) $s0;
                    $s1 = ($a[1] ?? NAN);
                    $s1 = is_nan($s1) ? $s0 : (float) $s1;
                    $n = self::scale($s0, $s1);
                    break;
                case 'rotate':
                    $n = self::rotate($num(0), $num(1), $num(2));
                    break;
                case 'skewX':
                    $n = self::skewX($num(0));
                    break;
                default:
                    $n = self::skewY($num(0));
            }
            $m = self::mul($m, $n);
        }

        return $m;
    }
}
