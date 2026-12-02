<?php

declare(strict_types=1);

namespace Folio\Templates;

use Folio\Builder\Page;
use Folio\Folio;
use Folio\Util\Chars;
use Folio\Util\Fmt;

final class IdCard
{
    public const THEMES = [
        'azure' => ['a' => '#0b3c8a', 'b' => '#1ea0f2', 'ink' => '#0f172a', 'muted' => '#64748b'],
        'amber' => ['a' => '#7c2d12', 'b' => '#f59e0b', 'ink' => '#1c1917', 'muted' => '#78716c'],
    ];

    private static function bars(Page $p, float|int $x, float|int $y, float|int $w, float|int $h, string $str): void
    {
        // NOTE: the multiplies below intentionally use float (double) math:
        // the JS original overflows double precision before `>>> 0`, so exact
        // int64 arithmetic would produce a different sequence.
        $seed = 7;
        foreach (Chars::each($str) as [$ch, $cp]) {
            $seed = (int) fmod((float) $seed * 31.0 + $cp, 4294967296.0);
        }
        $cx = $x;
        while ($cx < $x + $w - 3) {
            $seed = (int) fmod((float) $seed * 1103515245.0 + 12345.0, 4294967296.0);
            $bw = 1 + (int) floor($seed / 4294967296 * 3);
            $p->rect($cx, $y, $bw, $h, ['fill' => '#111']);
            $seed = (int) fmod((float) $seed * 1103515245.0 + 12345.0, 4294967296.0);
            $cx += $bw + 1 + (int) floor($seed / 4294967296 * 2);
        }
    }

    public static function def(): array
    {
        return [
            'themes' => self::THEMES,
            'title' => 'Student / staff ID card',
            'description' => 'CR80 two-sided ID card (front and back) with photo placeholder or your own image, and a decorative bar pattern. Themes: azure, amber.',
            'docOptions' => ['size' => 'ID', 'orientation' => 'landscape', 'margin' => 0, 'title' => 'ID Card'],
            'sample' => ['org' => 'Northfield Academy', 'role' => 'STUDENT', 'name' => 'Naomi Ewane', 'id' => 'NA-2024-0381', 'cls' => 'Form 4 Science', 'valid' => '07 / 2027', 'blood' => 'O+', 'phone' => '+237 600 000 000',
                'address' => '12 Garden Avenue, Bonanjo, Douala', 'back' => 'This card is the property of Northfield Academy. If found, please return it to the address above. Not transferable.', 'photo' => null],
            'render' => [self::class, 'render'],
        ];
    }

    /** @param array<string,mixed> $d @param array<string,mixed> $o */
    public static function render(Folio $doc, array $d, array $o = []): void
    {
        $T = Kit::theme(self::THEMES, $o['theme'] ?? null, 'azure');
        // ---- front
        $p = $doc->addPage();
        $W = $p->width;
        $H = $p->height;
        $p->rect(0, 0, $W, $H, ['fill' => '#ffffff']);
        $p->rect(0, 0, $W, 62, ['fill' => $p->linearGradient([$T['a'], $T['b']], ['angle' => 100])]);
        $p->circle($W - 10, -8, 60, ['fill' => '#fff', 'opacity' => 0.1]);
        $p->circle(30, 31, 17, ['fill' => '#fff']);
        $p->text(mb_substr(Kit::initials($d['org']), 0, 1, 'UTF-8'), 30, 39, ['align' => 'center', 'font' => 'Playfair Display', 'bold' => true, 'size' => 22, 'color' => $T['a']]);
        $p->text($d['org'], 56, 30, ['font' => 'Playfair Display', 'bold' => true, 'size' => 15, 'color' => '#fff']);
        $p->text($d['role'] . ' IDENTITY CARD', 56, 46, ['font' => 'Poppins', 'size' => 6.5, 'letterSpacing' => 1.8, 'color' => '#dbeafe']);
        $px = 22;
        $py = 78;
        $pw = 84;
        $ph = 100;
        $p->rect($px - 3, $py - 3, $pw + 6, $ph + 6, ['rx' => 8, 'fill' => $p->linearGradient([$T['a'], $T['b']], ['angle' => 135])]);
        if (!empty($d['photo'])) {
            $p->image($d['photo'], $px, $py, $pw, $ph, ['fit' => 'cover', 'clip' => 6]);
        } else {
            $p->rect($px, $py, $pw, $ph, ['rx' => 6, 'fill' => '#e2e8f0']);
            $p->circle($px + $pw / 2, $py + 38, 20, ['fill' => '#94a3b8']);
            $p->path('M' . ($px + 8) . ' ' . ($py + $ph) . ' C' . ($px + 10) . ' ' . ($py + 66) . ' ' . ($px + $pw - 10) . ' ' . ($py + 66) . ' ' . ($px + $pw - 8) . ' ' . ($py + $ph) . ' Z', ['fill' => '#94a3b8']);
        }
        $x = $px + $pw + 22;
        $p->text($d['name'], $x, 100, ['font' => 'Poppins', 'bold' => true, 'size' => 15, 'color' => $T['ink']]);
        foreach ([['ID NO.', $d['id']], ['CLASS', $d['cls']], ['VALID UNTIL', $d['valid']], ['BLOOD GROUP', $d['blood']]] as $i => [$k, $v]) {
            $p->text($k, $x, 124 + $i * 15.5, ['font' => 'Poppins', 'bold' => true, 'size' => 6, 'letterSpacing' => 1.2, 'color' => $T['b']]);
            $p->text($v, $x + 62, 124 + $i * 15.5, ['font' => 'Poppins', 'size' => 8.5, 'color' => $T['ink']]);
        }
        $p->rect(0, $H - 6, $W, 6, ['fill' => $p->linearGradient([$T['a'], $T['b']], ['angle' => 90])]);
        // ---- back
        $p = $doc->addPage();
        $p->rect(0, 0, $W, $H, ['fill' => '#f8fafc']);
        $p->rect(0, 22, $W, 30, ['fill' => '#111827']);
        $p->textBlock($d['back'], ['x' => 22, 'y' => 66, 'width' => $W - 44, 'font' => 'Poppins', 'size' => 7.5, 'lineHeight' => 1.5, 'color' => $T['muted'], 'align' => 'center']);
        $p->text('EMERGENCY CONTACT', 22, 128, ['font' => 'Poppins', 'bold' => true, 'size' => 6.5, 'letterSpacing' => 1.6, 'color' => $T['b']]);
        $p->text($d['phone'], 22, 142, ['font' => 'Poppins', 'size' => 10, 'bold' => true, 'color' => $T['ink']]);
        $p->textBlock($d['address'], ['x' => 22, 'y' => 150, 'width' => 120, 'font' => 'Poppins', 'size' => 7.5, 'color' => $T['muted']]);
        $p->rect($W - 170, 118, 148, 52, ['rx' => 6, 'fill' => '#fff', 'stroke' => '#e2e8f0']);
        self::bars($p, $W - 160, 126, 128, 26, Fmt::jsString($d['id']));
        $p->text($d['id'], $W - 96, 164, ['align' => 'center', 'font' => 'Poppins', 'size' => 7, 'letterSpacing' => 2, 'color' => $T['ink']]);
        $p->rect(0, $H - 6, $W, 6, ['fill' => $p->linearGradient([$T['a'], $T['b']], ['angle' => 90])]);
    }
}
