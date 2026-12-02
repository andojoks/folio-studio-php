<?php

declare(strict_types=1);

namespace Folio\Render;

/**
 * Path geometry: SVG path data and basic shapes -> normalized segments
 * (M, L, C, Z), bounding boxes. Port of folio/src/render/geometry.js.
 *
 * Segments are arrays: ['c'=>'M'|'L', 'x'=>f, 'y'=>f],
 * ['c'=>'C', 'x1'=>f,'y1'=>f,'x2'=>f,'y2'=>f,'x'=>f,'y'=>f], ['c'=>'Z'].
 */
final class Geometry
{
    public const K = 0.5522847498307936; // circle -> bezier constant

    /** @return array<int,array<string,mixed>> */
    private static function arcToBeziers(float $x0, float $y0, float $rx, float $ry, float $phiDeg, float $fa, float $fs, float $x, float $y): array
    {
        if (!$rx || !$ry) {
            return [['c' => 'L', 'x' => $x, 'y' => $y]];
        }
        $rx = abs($rx);
        $ry = abs($ry);
        $phi = $phiDeg * M_PI / 180;
        $cp = cos($phi);
        $sp = sin($phi);
        $dx = ($x0 - $x) / 2;
        $dy = ($y0 - $y) / 2;
        $x1 = $cp * $dx + $sp * $dy;
        $y1 = -$sp * $dx + $cp * $dy;
        $lam = ($x1 * $x1) / ($rx * $rx) + ($y1 * $y1) / ($ry * $ry);
        if ($lam > 1) {
            $s = sqrt($lam);
            $rx *= $s;
            $ry *= $s;
        }
        $sign = $fa == $fs ? -1 : 1;
        $num = $rx * $rx * $ry * $ry - $rx * $rx * $y1 * $y1 - $ry * $ry * $x1 * $x1;
        $den = $rx * $rx * $y1 * $y1 + $ry * $ry * $x1 * $x1;
        // Mirror JS exactly (float division; may yield INF/NAN for degenerate arcs).
        $co = $sign * sqrt(max(0, $num / (float) $den));
        $cxp = $co * $rx * $y1 / $ry;
        $cyp = -$co * $ry * $x1 / $rx;
        $cx = $cp * $cxp - $sp * $cyp + ($x0 + $x) / 2;
        $cy = $sp * $cxp + $cp * $cyp + ($y0 + $y) / 2;
        $ang = fn ($ux, $uy, $vx, $vy) => atan2($ux * $vy - $uy * $vx, $ux * $vx + $uy * $vy);
        $ux = ($x1 - $cxp) / $rx;
        $uy = ($y1 - $cyp) / $ry;
        $vx = (-$x1 - $cxp) / $rx;
        $vy = (-$y1 - $cyp) / $ry;
        $th1 = $ang(1, 0, $ux, $uy);
        $dth = $ang($ux, $uy, $vx, $vy);
        if (!$fs && $dth > 0) {
            $dth -= 2 * M_PI;
        } elseif ($fs && $dth < 0) {
            $dth += 2 * M_PI;
        }
        $n = max(1, (int) ceil(abs($dth) / (M_PI / 2) - 1e-9));
        $d = $dth / $n;
        $t = 4 / 3 * tan($d / 4);
        $P = function ($th) use ($cx, $cy, $rx, $ry, $cp, $sp) {
            return [
                $cx + $rx * cos($th) * $cp - $ry * sin($th) * $sp,
                $cy + $rx * cos($th) * $sp + $ry * sin($th) * $cp,
            ];
        };
        $D = function ($th) use ($rx, $ry, $cp, $sp) {
            return [
                -$rx * sin($th) * $cp - $ry * cos($th) * $sp,
                -$rx * sin($th) * $sp + $ry * cos($th) * $cp,
            ];
        };
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $th1 + $i * $d;
            $b = $a + $d;
            $p0 = $P($a);
            $p1 = $P($b);
            $d0 = $D($a);
            $d1 = $D($b);
            $out[] = [
                'c' => 'C',
                'x1' => $p0[0] + $t * $d0[0], 'y1' => $p0[1] + $t * $d0[1],
                'x2' => $p1[0] - $t * $d1[0], 'y2' => $p1[1] - $t * $d1[1],
                'x' => $i === $n - 1 ? $x : $p1[0],
                'y' => $i === $n - 1 ? $y : $p1[1],
            ];
        }

        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public static function parsePathData(string $d): array
    {
        $segs = [];
        $i = 0;
        $cmd = null;
        $cx = 0;
        $cy = 0;
        $sx = 0;
        $sy = 0;
        $lcx = 0;
        $lcy = 0;
        $lastC = '';
        $n = strlen($d);
        $ws = function () use (&$i, $n, $d) {
            while ($i < $n && ($d[$i] === ' ' || $d[$i] === ',' || $d[$i] === "\n" || $d[$i] === "\t" || $d[$i] === "\r")) {
                $i++;
            }
        };
        $num = function () use (&$i, $n, $d, $ws) {
            $ws();
            if (preg_match('/\G[+-]?(?:\d*\.?\d+|\d+\.?)(?:[eE][+-]?\d+)?/', $d, $m, 0, $i)) {
                $i += strlen($m[0]);

                return (float) $m[0];
            }

            return NAN;
        };
        $flag = function () use (&$i, $n, $d, $ws) {
            $ws();
            $c = $i < $n ? $d[$i] : '';
            if ($c === '0' || $c === '1') {
                $i++;

                return (int) $c;
            }

            return NAN;
        };
        for (;;) {
            $ws();
            if ($i >= $n) {
                break;
            }
            $ch = $d[$i];
            if (preg_match('/[a-zA-Z]/', $ch)) {
                $cmd = $ch;
                $i++;
                if ($cmd === 'Z' || $cmd === 'z') {
                    $segs[] = ['c' => 'Z'];
                    $cx = $sx;
                    $cy = $sy;
                    $lastC = 'Z';
                    continue;
                }
            } elseif ($cmd === null) {
                break;
            }
            $rel = $cmd === strtolower($cmd);
            $C = strtoupper($cmd);
            $ox = $rel ? $cx : 0;
            $oy = $rel ? $cy : 0;
            $ok = true;
            if ($C === 'M') {
                $x = $num() + $ox;
                $y = $num() + $oy;
                $ok = !is_nan($x + $y);
                if ($ok) {
                    $segs[] = ['c' => 'M', 'x' => $x, 'y' => $y];
                    $cx = $sx = $x;
                    $cy = $sy = $y;
                    $cmd = $rel ? 'l' : 'L';
                }
            } elseif ($C === 'L') {
                $x = $num() + $ox;
                $y = $num() + $oy;
                $ok = !is_nan($x + $y);
                if ($ok) {
                    $segs[] = ['c' => 'L', 'x' => $x, 'y' => $y];
                    $cx = $x;
                    $cy = $y;
                }
            } elseif ($C === 'H') {
                $x = $num() + $ox;
                $ok = !is_nan($x);
                if ($ok) {
                    $segs[] = ['c' => 'L', 'x' => $x, 'y' => $cy];
                    $cx = $x;
                }
            } elseif ($C === 'V') {
                $y = $num() + $oy;
                $ok = !is_nan($y);
                if ($ok) {
                    $segs[] = ['c' => 'L', 'x' => $cx, 'y' => $y];
                    $cy = $y;
                }
            } elseif ($C === 'C') {
                $x1 = $num() + $ox;
                $y1 = $num() + $oy;
                $x2 = $num() + $ox;
                $y2 = $num() + $oy;
                $x = $num() + $ox;
                $y = $num() + $oy;
                $ok = !is_nan($x1 + $y1 + $x2 + $y2 + $x + $y);
                if ($ok) {
                    $segs[] = ['c' => 'C', 'x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2, 'x' => $x, 'y' => $y];
                    $lcx = $x2;
                    $lcy = $y2;
                    $cx = $x;
                    $cy = $y;
                }
            } elseif ($C === 'S') {
                $x2 = $num() + $ox;
                $y2 = $num() + $oy;
                $x = $num() + $ox;
                $y = $num() + $oy;
                $ok = !is_nan($x2 + $y2 + $x + $y);
                if ($ok) {
                    $x1 = $lastC === 'C' ? 2 * $cx - $lcx : $cx;
                    $y1 = $lastC === 'C' ? 2 * $cy - $lcy : $cy;
                    $segs[] = ['c' => 'C', 'x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2, 'x' => $x, 'y' => $y];
                    $lcx = $x2;
                    $lcy = $y2;
                    $cx = $x;
                    $cy = $y;
                }
            } elseif ($C === 'Q' || $C === 'T') {
                $qx = null;
                $qy = null;
                if ($C === 'Q') {
                    $qx = $num() + $ox;
                    $qy = $num() + $oy;
                }
                $x = $num() + $ox;
                $y = $num() + $oy;
                $ok = !is_nan($x + $y);
                if ($ok) {
                    if ($C === 'T') {
                        $qx = $lastC === 'Q' ? 2 * $cx - $lcx : $cx;
                        $qy = $lastC === 'Q' ? 2 * $cy - $lcy : $cy;
                    }
                    $segs[] = [
                        'c' => 'C',
                        'x1' => $cx + 2 / 3 * ($qx - $cx), 'y1' => $cy + 2 / 3 * ($qy - $cy),
                        'x2' => $x + 2 / 3 * ($qx - $x), 'y2' => $y + 2 / 3 * ($qy - $y),
                        'x' => $x, 'y' => $y,
                    ];
                    $lcx = $qx;
                    $lcy = $qy;
                    $cx = $x;
                    $cy = $y;
                }
            } elseif ($C === 'A') {
                $rx = $num();
                $ry = $num();
                $rot = $num();
                $fa = $flag();
                $fs = $flag();
                $x = $num() + $ox;
                $y = $num() + $oy;
                $ok = !is_nan($rx + $ry + $rot + $fa + $fs + $x + $y);
                if ($ok) {
                    foreach (self::arcToBeziers($cx, $cy, $rx, $ry, $rot, $fa, $fs, $x, $y) as $s) {
                        $segs[] = $s;
                    }
                    $cx = $x;
                    $cy = $y;
                }
            } else {
                break;
            }
            if (!$ok) {
                break;
            }
            $lastC = $C === 'S' ? 'C' : ($C === 'T' ? 'Q' : $C);
        }

        return $segs;
    }

    /** @return array<int,array<string,mixed>> */
    public static function rectSegs(float $x, float $y, float $w, float $h, float $rx = 0, float $ry = 0): array
    {
        if ($rx || $ry) {
            if (!$rx) {
                $rx = $ry;
            }
            if (!$ry) {
                $ry = $rx;
            }
            $rx = min($rx, $w / 2);
            $ry = min($ry, $h / 2);
            $kx = self::K * $rx;
            $ky = self::K * $ry;
            $r = $x + $w;
            $b = $y + $h;

            return [
                ['c' => 'M', 'x' => $x + $rx, 'y' => $y],
                ['c' => 'L', 'x' => $r - $rx, 'y' => $y],
                ['c' => 'C', 'x1' => $r - $rx + $kx, 'y1' => $y, 'x2' => $r, 'y2' => $y + $ry - $ky, 'x' => $r, 'y' => $y + $ry],
                ['c' => 'L', 'x' => $r, 'y' => $b - $ry],
                ['c' => 'C', 'x1' => $r, 'y1' => $b - $ry + $ky, 'x2' => $r - $rx + $kx, 'y2' => $b, 'x' => $r - $rx, 'y' => $b],
                ['c' => 'L', 'x' => $x + $rx, 'y' => $b],
                ['c' => 'C', 'x1' => $x + $rx - $kx, 'y1' => $b, 'x2' => $x, 'y2' => $b - $ry + $ky, 'x' => $x, 'y' => $b - $ry],
                ['c' => 'L', 'x' => $x, 'y' => $y + $ry],
                ['c' => 'C', 'x1' => $x, 'y1' => $y + $ry - $ky, 'x2' => $x + $rx - $kx, 'y2' => $y, 'x' => $x + $rx, 'y' => $y],
                ['c' => 'Z'],
            ];
        }

        return [
            ['c' => 'M', 'x' => $x, 'y' => $y],
            ['c' => 'L', 'x' => $x + $w, 'y' => $y],
            ['c' => 'L', 'x' => $x + $w, 'y' => $y + $h],
            ['c' => 'L', 'x' => $x, 'y' => $y + $h],
            ['c' => 'Z'],
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public static function ellipseSegs(float $cx, float $cy, float $rx, float $ry): array
    {
        $kx = self::K * $rx;
        $ky = self::K * $ry;

        return [
            ['c' => 'M', 'x' => $cx + $rx, 'y' => $cy],
            ['c' => 'C', 'x1' => $cx + $rx, 'y1' => $cy + $ky, 'x2' => $cx + $kx, 'y2' => $cy + $ry, 'x' => $cx, 'y' => $cy + $ry],
            ['c' => 'C', 'x1' => $cx - $kx, 'y1' => $cy + $ry, 'x2' => $cx - $rx, 'y2' => $cy + $ky, 'x' => $cx - $rx, 'y' => $cy],
            ['c' => 'C', 'x1' => $cx - $rx, 'y1' => $cy - $ky, 'x2' => $cx - $kx, 'y2' => $cy - $ry, 'x' => $cx, 'y' => $cy - $ry],
            ['c' => 'C', 'x1' => $cx + $kx, 'y1' => $cy - $ry, 'x2' => $cx + $rx, 'y2' => $cy - $ky, 'x' => $cx + $rx, 'y' => $cy],
            ['c' => 'Z'],
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public static function polySegs(mixed $points, bool $close): array
    {
        $raw = trim((string) ($points ?? ''));
        $parts = $raw === '' ? [] : preg_split('/[\s,]+/', $raw);
        $nums = [];
        foreach ($parts ?: [] as $p) {
            // Mirror JS Number(): '' -> 0, numeric strings -> float, else NaN (dropped).
            if ($p === '') {
                $nums[] = 0;
            } elseif (is_numeric($p)) {
                $nums[] = (float) $p;
            }
        }
        $segs = [];
        for ($i = 0; $i + 1 < count($nums); $i += 2) {
            $segs[] = ['c' => $i ? 'L' : 'M', 'x' => $nums[$i], 'y' => $nums[$i + 1]];
        }
        if ($close && count($segs)) {
            $segs[] = ['c' => 'Z'];
        }

        return $segs;
    }

    /**
     * Transform segments by matrix m.
     *
     * @param array<int,array<string,mixed>> $segs
     * @param float[] $m
     * @return array<int,array<string,mixed>>
     */
    public static function transformSegs(array $segs, array $m): array
    {
        $t = fn ($x, $y) => [$m[0] * $x + $m[2] * $y + $m[4], $m[1] * $x + $m[3] * $y + $m[5]];
        $out = [];
        foreach ($segs as $s) {
            if ($s['c'] === 'Z') {
                $out[] = $s;
            } elseif ($s['c'] === 'C') {
                $a = $t($s['x1'], $s['y1']);
                $b = $t($s['x2'], $s['y2']);
                $c = $t($s['x'], $s['y']);
                $out[] = ['c' => 'C', 'x1' => $a[0], 'y1' => $a[1], 'x2' => $b[0], 'y2' => $b[1], 'x' => $c[0], 'y' => $c[1]];
            } else {
                $p = $t($s['x'], $s['y']);
                $out[] = ['c' => $s['c'], 'x' => $p[0], 'y' => $p[1]];
            }
        }

        return $out;
    }

    /**
     * Bounding box [x0,y0,x1,y1] of segments (curves sampled), or null when empty.
     *
     * @param array<int,array<string,mixed>> $segs
     * @return float[]|null
     */
    public static function segsBox(array $segs): ?array
    {
        $x0 = INF;
        $y0 = INF;
        $x1 = -INF;
        $y1 = -INF;
        $cx = 0;
        $cy = 0;
        $add = function ($x, $y) use (&$x0, &$y0, &$x1, &$y1) {
            if ($x < $x0) {
                $x0 = $x;
            }
            if ($x > $x1) {
                $x1 = $x;
            }
            if ($y < $y0) {
                $y0 = $y;
            }
            if ($y > $y1) {
                $y1 = $y;
            }
        };
        foreach ($segs as $s) {
            if ($s['c'] === 'M' || $s['c'] === 'L') {
                $add($s['x'], $s['y']);
                $cx = $s['x'];
                $cy = $s['y'];
            } elseif ($s['c'] === 'C') {
                for ($k = 1; $k <= 16; $k++) {
                    $t = $k / 16;
                    $u = 1 - $t;
                    $add(
                        $u * $u * $u * $cx + 3 * $u * $u * $t * $s['x1'] + 3 * $u * $t * $t * $s['x2'] + $t * $t * $t * $s['x'],
                        $u * $u * $u * $cy + 3 * $u * $u * $t * $s['y1'] + 3 * $u * $t * $t * $s['y2'] + $t * $t * $t * $s['y']
                    );
                }
                $cx = $s['x'];
                $cy = $s['y'];
            }
        }

        return $x0 === INF ? null : [$x0, $y0, $x1, $y1];
    }
}
