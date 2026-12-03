<?php

declare(strict_types=1);

namespace Folio\Templates;

use Folio\Builder\Canvas;
use Folio\Util\Fmt;

/** Small helpers shared by the bundled templates. Port of folio/templates/_kit.js. */
final class Kit
{
    public const GOLD = ['#8f6a0a', '#f4dc86', '#b8890f', '#f9e9a8', '#9a7209'];

    public static function initials(mixed $s): string
    {
        $words = array_values(array_filter(preg_split('/\s+/', Fmt::jsString($s)) ?: [], fn ($w) => $w !== ''));
        $out = '';
        foreach (array_slice($words, 0, 3) as $w) {
            $out .= mb_strtoupper(mb_substr($w, 0, 1, 'UTF-8'), 'UTF-8');
        }

        return $out;
    }

    /**
     * @param array<string,array<string,string>> $themes
     * @param string|array<string,string>|null $opt
     */
    public static function theme(array $themes, mixed $opt, string $fallback): array
    {
        $base = $themes[is_string($opt) ? $opt : $fallback] ?? $themes[$fallback];

        return (is_array($opt) && count($opt)) ? array_merge($base, $opt) : $base;
    }

    public static function goldGradient(Canvas $c, float|int $angle = 135): string
    {
        return $c->linearGradient(
            [[0, self::GOLD[0]], [0.3, self::GOLD[1]], [0.55, self::GOLD[2]], [0.8, self::GOLD[3]], [1, self::GOLD[4]]],
            ['angle' => $angle]
        );
    }

    /**
     * Place an optional image asset (logo, photo, signature…). Unlike
     * Canvas::image(), a source that cannot be loaded — a remote URL that
     * cannot be fetched offline, a missing file, unrecognised bytes — is
     * skipped instead of failing the whole document: the template renders
     * without that asset. Returns the <image> element, or null when skipped.
     *
     * @param string|array<int> $src
     * @param array<string,mixed> $o
     */
    public static function safeImage(Canvas $c, string|array $src, float|int $x, float|int $y, float|int|null $w, float|int|null $h, array $o = []): ?\Folio\El
    {
        try {
            return $c->image($src, $x, $y, $w, $h, $o);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** n-point star / scalloped seal polygon. */
    public static function starPoints(float $cx, float $cy, float $r1, float $r2, int $n): array
    {
        $pts = [];
        for ($i = 0; $i < $n * 2; $i++) {
            $a = M_PI * $i / $n - M_PI / 2;
            $r = $i % 2 ? $r2 : $r1;
            $pts[] = [(float) Fmt::toFixed($cx + $r * cos($a), 2), (float) Fmt::toFixed($cy + $r * sin($a), 2)];
        }

        return $pts;
    }

    public static function money(mixed $v, string $cur = '$'): string
    {
        $n = is_numeric($v) ? (float) $v : NAN;
        if (is_nan($n)) {
            return $cur . 'NaN';
        }
        if (is_infinite($n)) {
            return $cur . ($n > 0 ? '∞' : '-∞');
        }

        return $cur . number_format($n, 2, '.', ',');
    }
}
