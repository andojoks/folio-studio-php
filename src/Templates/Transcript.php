<?php

declare(strict_types=1);

namespace Folio\Templates;

use Folio\Builder\Page;
use Folio\Folio;
use Folio\Util\Fmt;

final class Transcript
{
    public const THEMES = [
        'ink' => ['accent' => '#1f2a44', 'accent2' => '#8a6d3b', 'tint' => '#f5f2ea', 'line' => '#d8d2c2', 'ink' => '#1a1a1a', 'muted' => '#6b7280'],
        'green' => ['accent' => '#17402c', 'accent2' => '#9a7b2f', 'tint' => '#f1f6f2', 'line' => '#cfdcd2', 'ink' => '#14201a', 'muted' => '#64748b'],
    ];

    private const POINTS = ['A+' => 4.0, 'A' => 4.0, 'A-' => 3.7, 'B+' => 3.3, 'B' => 3.0, 'B-' => 2.7, 'C+' => 2.3, 'C' => 2.0, 'C-' => 1.7, 'D' => 1.0, 'F' => 0];

    private static function seal(Page $p, float $cx, float $cy, float $r, string $gold): void
    {
        $p->polygon(Kit::starPoints($cx, $cy, $r, $r * 0.9, 32), ['fill' => $gold, 'stroke' => '#7a5b08', 'strokeWidth' => 0.5]);
        $p->circle($cx, $cy, $r * 0.76, ['fill' => 'none', 'stroke' => '#fff', 'strokeWidth' => 1.4, 'strokeOpacity' => 0.85]);
        $p->text('OFFICIAL', $cx, $cy - 1, ['align' => 'center', 'font' => 'Cinzel', 'bold' => true, 'size' => $r * 0.21, 'letterSpacing' => 1, 'color' => '#fff']);
        $p->text('SEAL', $cx, $cy + $r * 0.26, ['align' => 'center', 'font' => 'Cinzel', 'size' => $r * 0.18, 'letterSpacing' => 4, 'color' => '#fff']);
    }

    public static function def(): array
    {
        return [
            'themes' => self::THEMES,
            'title' => 'Academic transcript',
            'description' => 'Multi-page official transcript: semester sections, GPA calculation, repeating header, page numbers, watermark and registrar seal. The institution logo, registrar signature and seal are replaceable image assets from the builder gallery. Themes: ink, green.',
            'docOptions' => ['size' => 'A4', 'margin' => 0, 'title' => 'Academic Transcript'],
            'sample' => [
                'institution' => 'Northfield University', 'logo' => null, 'sealImage' => null, 'registrarSignatureImage' => null, 'office' => 'Office of the Registrar', 'address' => '12 Garden Avenue, Douala · registrar@northfield.example',
                'student' => ['name' => 'Amara Nkemelu', 'id' => 'NU-20210417', 'dob' => 'March 3, 2003', 'program' => 'B.Sc. Computer Science', 'admitted' => 'September 2021', 'graduated' => 'June 2025', 'degree' => 'Bachelor of Science, First Class Honours'],
                'semesters' => [
                    ['name' => 'Fall 2021', 'courses' => [['CSC101', 'Introduction to Programming', 4, 'A'], ['MTH101', 'Calculus I', 4, 'A-'], ['PHY101', 'General Physics I', 3, 'B+'], ['ENG101', 'Academic Writing', 3, 'A'], ['STA101', 'Statistics for Scientists', 3, 'B+']]],
                    ['name' => 'Spring 2022', 'courses' => [['CSC102', 'Data Structures', 4, 'A'], ['MTH102', 'Calculus II', 4, 'B+'], ['PHY102', 'General Physics II', 3, 'B'], ['CSC110', 'Discrete Mathematics', 3, 'A-'], ['HUM110', 'Ethics and Society', 2, 'A']]],
                    ['name' => 'Fall 2022', 'courses' => [['CSC201', 'Algorithms', 4, 'A-'], ['CSC210', 'Computer Organization', 3, 'B+'], ['MTH201', 'Linear Algebra', 3, 'A'], ['CSC220', 'Databases', 3, 'A'], ['CSC230', 'Object-Oriented Design', 3, 'A-']]],
                    ['name' => 'Spring 2023', 'courses' => [['CSC202', 'Operating Systems', 4, 'B+'], ['CSC240', 'Web Technologies', 3, 'A'], ['MTH210', 'Probability', 3, 'B'], ['CSC250', 'Software Engineering', 3, 'A'], ['ECO101', 'Principles of Economics', 3, 'A-']]],
                    ['name' => 'Fall 2023', 'courses' => [['CSC301', 'Computer Networks', 3, 'A'], ['CSC310', 'Machine Learning', 4, 'A'], ['CSC320', 'Compilers', 3, 'B+'], ['CSC330', 'Human-Computer Interaction', 3, 'A'], ['CSC399', 'Internship', 2, 'A']]],
                    ['name' => 'Spring 2024', 'courses' => [['CSC302', 'Distributed Systems', 3, 'A-'], ['CSC340', 'Information Security', 3, 'A'], ['CSC350', 'Mobile Development', 3, 'A'], ['CSC360', 'Cloud Computing', 3, 'A'], ['CSC390', 'Research Methods', 2, 'A-']]],
                    ['name' => 'Fall 2024', 'courses' => [['CSC401', 'Capstone Project I', 4, 'A'], ['CSC410', 'Advanced Databases', 3, 'A-'], ['CSC420', 'Artificial Intelligence', 3, 'A'], ['CSC430', 'Parallel Computing', 3, 'B+']]],
                    ['name' => 'Spring 2025', 'courses' => [['CSC402', 'Capstone Project II', 4, 'A'], ['CSC440', 'Data Engineering', 3, 'A'], ['CSC450', 'Professional Practice', 2, 'A'], ['HUM401', 'Entrepreneurship', 3, 'A-']]],
                ],
                'registrar' => 'Dr. Paul Etoundi', 'docId' => 'TR-2025-004117', 'issued' => 'July 2, 2025',
            ],
            'render' => [self::class, 'render'],
        ];
    }

    /** @param array<string,mixed> $d @param array<string,mixed> $o */
    public static function render(Folio $doc, array $d, array $o = []): void
    {
        $T = Kit::theme(self::THEMES, $o['theme'] ?? null, 'ink');
        $page = null;
        $newPage = function ($first) use ($doc, $d, $T, &$page) {
            $page = $doc->addPage();
            $p = $page;
            $W = $p->width;
            $L = 48;
            $R = $W - 48;
            $gold = Kit::goldGradient($p);
            $p->rect(0, 0, $W, 10, ['fill' => $T['accent']]);
            $p->rect(0, 10, $W, 3, ['fill' => $gold]);
            $wm = $p->layer('watermark', ['order' => -10]);
            $wm->text('OFFICIAL', $W / 2, 640, ['align' => 'center', 'font' => 'Cinzel', 'bold' => true, 'size' => 130, 'color' => $T['accent'], 'opacity' => 0.045, 'transform' => 'rotate(-32 ' . Fmt::str($W / 2) . ' 640)']);
            if ($first) {
                // a logo image asset sits centred above the institution name when set
                if (!empty($d['logo'])) {
                    Kit::safeImage($p, $d['logo'], $W / 2 - 50, 20, 100, 36, ['fit' => 'contain']);
                }
                $p->text(mb_strtoupper($d['institution'], 'UTF-8'), $W / 2, 64, ['align' => 'center', 'font' => 'Cinzel', 'bold' => true, 'size' => 24, 'letterSpacing' => 3, 'color' => $T['accent']]);
                $p->text($d['office'], $W / 2, 86, ['align' => 'center', 'font' => 'Lora', 'italic' => true, 'size' => 13, 'color' => $T['accent2']]);
                $p->text($d['address'], $W / 2, 104, ['align' => 'center', 'font' => 'Poppins', 'size' => 8.5, 'color' => $T['muted']]);
                $p->line($L, 120, $R, 120, ['stroke' => $T['accent'], 'strokeWidth' => 1.4]);
                $p->line($L, 124, $R, 124, ['stroke' => '#b8890f', 'strokeWidth' => 0.6]);
                $p->text('OFFICIAL ACADEMIC TRANSCRIPT', $W / 2, 156, ['align' => 'center', 'font' => 'Poppins', 'bold' => true, 'size' => 13, 'letterSpacing' => 4, 'color' => $T['ink']]);
                $s = $d['student'];
                $sy = 176;
                $p->rect($L, $sy, $R - $L, 112, ['fill' => $T['tint'], 'stroke' => $T['line']]);
                foreach ([['Student name', $s['name']], ['Student ID', $s['id']], ['Date of birth', $s['dob']], ['Programme', $s['program']], ['Admitted', $s['admitted']], ['Graduated', $s['graduated']]] as $i => [$k, $v]) {
                    $col = $i % 2;
                    $row = (int) floor($i / 2);
                    $x = $L + 16 + $col * 250;
                    $y = $sy + 28 + $row * 36;
                    $p->text(mb_strtoupper($k, 'UTF-8'), $x, $y - 7, ['font' => 'Poppins', 'bold' => true, 'size' => 7, 'letterSpacing' => 1.4, 'color' => $T['accent2']]);
                    $p->text($v, $x, $y + 6, ['font' => 'Poppins', 'size' => 10.5, 'color' => $T['ink'], 'bold' => $i === 0]);
                }

                return 308;
            }
            $p->text($d['institution'] . ' · Academic Transcript', $L, 48, ['font' => 'Poppins', 'size' => 9, 'color' => $T['muted']]);
            $p->text($d['student']['name'] . ' · ' . $d['student']['id'], $R, 48, ['align' => 'right', 'font' => 'Poppins', 'size' => 9, 'color' => $T['muted']]);
            $p->line($L, 58, $R, 58, ['stroke' => $T['line']]);

            return 80;
        };
        $y = $newPage(true);
        $L = 48;
        $width = $page->width - 96;
        $bottom = $page->height - 90;
        $totCredits = 0;
        $totPoints = 0;
        $rows = [];
        $validation = $o['validation'] ?? $doc->docOptions['validation'];
        foreach ($d['semesters'] as $s) {
            $rows[] = ['_span' => $s['name'], '_fill' => $T['accent'], '_style' => ['color' => '#fff', 'fontSize' => 10, 'letterSpacing' => 1]];
            $c = 0;
            $pts = 0;
            foreach ($s['courses'] as [$code, $title, $cr, $g]) {
                // A grade code outside the A–F scale throws in strict mode
                // and is treated as F (0 points) with a warning in lenient mode.
                if (!isset(self::POINTS[$g])) {
                    if ($validation === 'strict') {
                        throw new \RuntimeException('Folio validation error: transcript course "' . $code . '" has bad grade code "' . Fmt::jsString($g) . '" (expected A–F)');
                    }
                    $doc->addWarning('Folio validation warning: transcript course "' . $code . '" has bad grade code "' . Fmt::jsString($g) . '"; treated as F');
                    $g = 'F';
                }
                $c += $cr;
                $pts += $cr * self::POINTS[$g];
                $rows[] = [$code, $title, $cr, $g, Fmt::toFixed($cr * self::POINTS[$g], 1)];
            }
            $totCredits += $c;
            $totPoints += $pts;
            // (The JS builds an intermediate summary row here and immediately
            // overwrites it; only the final form below survives.)
            $rows[] = [0 => '', 1 => 'Semester GPA: ' . Fmt::toFixed($pts / $c, 2) . '    ·    Cumulative: ' . Fmt::toFixed($totPoints / $totCredits, 2), 2 => $c, 3 => '', 4 => Fmt::toFixed($pts, 1), '_fill' => $T['tint'], '_style' => ['bold' => true, 'fontSize' => 9, 'color' => $T['accent']]];
        }
        $res = $page->table(['x' => $L, 'y' => $y, 'width' => $width, 'bottom' => $bottom, 'font' => 'Poppins', 'fontSize' => 9.5, 'padding' => [5.5, 8], 'border' => $T['line'], 'outer' => false, 'headerStyle' => ['fill' => $T['ink'], 'fontSize' => 8.5],
            'columns' => [
                ['key' => 0, 'title' => 'Code', 'width' => 70],
                ['key' => 1, 'title' => 'Course title', 'width' => '1*'],
                ['key' => 2, 'title' => 'Credits', 'width' => 56, 'align' => 'center'],
                ['key' => 3, 'title' => 'Grade', 'width' => 50, 'align' => 'center'],
                ['key' => 4, 'title' => 'Points', 'width' => 56, 'align' => 'center'],
            ],
            'rows' => $rows, 'onOverflow' => function () use ($newPage, &$page) {
                $yy = $newPage(false);

                return ['page' => $page, 'y' => $yy];
            }]);
        $page = $res['page'];
        $y = $res['y'] + 22;
        // summary on the last page
        if ($y + 190 > $page->height - 40) {
            $y = $newPage(false);
        }
        $gpa = $totPoints / $totCredits;
        $cum = [['CREDITS EARNED', Fmt::jsString($totCredits)], ['CUMULATIVE GPA', Fmt::toFixed($gpa, 2) . ' / 4.00'], ['CLASSIFICATION', $gpa >= 3.6 ? 'First Class' : ($gpa >= 3.0 ? 'Second Class' : 'Pass')]];
        foreach ($cum as $i => [$k, $v]) {
            $w = ($width - 24) / 3;
            $x = $L + $i * ($w + 12);
            $page->rect($x, $y, $w, 62, ['rx' => 8, 'fill' => $i === 1 ? $page->linearGradient([$T['accent'], '#2f4270'], ['angle' => 120]) : $T['tint'], 'stroke' => $T['line']]);
            $page->text($k, $x + 14, $y + 22, ['font' => 'Poppins', 'bold' => true, 'size' => 7.5, 'letterSpacing' => 1.6, 'color' => $i === 1 ? '#cbd5e1' : $T['accent2']]);
            $page->text($v, $x + 14, $y + 47, ['font' => 'Poppins', 'bold' => true, 'size' => 17, 'color' => $i === 1 ? '#fff' : $T['ink']]);
        }
        $y += 92;
        $page->text('Degree conferred: ' . $d['student']['degree'], $L, $y, ['font' => 'Lora', 'italic' => true, 'size' => 12, 'color' => $T['ink']]);
        $sealGold = Kit::goldGradient($page);
        // a seal image asset replaces the drawn seal when set
        if (!empty($d['sealImage'])) {
            Kit::safeImage($page, $d['sealImage'], $page->width - 120 - 46, $y + 60 - 46, 92, 92, ['fit' => 'contain']);
        } else {
            self::seal($page, $page->width - 120, $y + 60, 46, $sealGold);
        }
        // a signature image asset replaces the script signature when set
        if (!empty($d['registrarSignatureImage'])) {
            Kit::safeImage($page, $d['registrarSignatureImage'], $L, $y + 22, 180, 40, ['fit' => 'contain']);
        } else {
            $page->text($d['registrar'], $L, $y + 66, ['font' => 'Pinyon Script', 'size' => 34, 'color' => $T['accent']]);
        }
        $page->line($L, $y + 76, $L + 200, $y + 76, ['stroke' => $T['ink'], 'strokeWidth' => 0.8]);
        $page->text($d['registrar'] . ', University Registrar', $L, $y + 92, ['font' => 'Poppins', 'size' => 9, 'color' => $T['muted']]);
        $page->text('Issued ' . $d['issued'], $L, $y + 106, ['font' => 'Poppins', 'size' => 9, 'color' => $T['muted']]);
        // footers with page numbers
        $doc->eachPage(function ($p, $i, $n) use ($d, $T) {
            $f = $p->layer('footer', ['order' => 50]);
            $f->line(48, $p->height - 52, $p->width - 48, $p->height - 52, ['stroke' => $T['line']]);
            $f->text('Document ' . $d['docId'] . '  ·  Not valid without the university seal', 48, $p->height - 32, ['font' => 'Poppins', 'size' => 8, 'color' => $T['muted']]);
            $f->text('Page ' . ($i + 1) . ' of ' . $n, $p->width - 48, $p->height - 32, ['align' => 'right', 'font' => 'Poppins', 'size' => 8, 'bold' => true, 'color' => $T['accent']]);
        });
    }
}
