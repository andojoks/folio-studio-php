<?php

declare(strict_types=1);

namespace Folio\Render;

use Folio\El;
use Folio\Font\Face;
use Folio\Font\Registry as FontRegistry;
use Folio\Pdf\Doc as PdfDoc;
use Folio\Pdf\Format;
use Folio\Pdf\PdfString;
use Folio\Pdf\Raw;
use Folio\Pdf\Ref;
use Folio\Pdf\Stream;
use Folio\Style;
use Folio\StyleSheet;
use Folio\TextLayout;
use Folio\Util\Bytes;
use Folio\Util\Color;
use Folio\Util\Fmt;
use Folio\Util\Matrix;

/**
 * SVG (resolved tree) -> PDF renderer. Handles shapes, paths, gradients
 * (linear/radial, with stop opacity), tiling patterns, clip paths, group
 * opacity, text with embedded subset fonts, images, links.
 * Port of folio/src/render/pdf.js.
 */
class PdfRenderer
{
    private const SKIP = [
        'defs' => true, 'clipPath' => true, 'mask' => true, 'pattern' => true,
        'linearGradient' => true, 'radialGradient' => true, 'symbol' => true,
        'style' => true, 'title' => true, 'desc' => true, 'metadata' => true,
        'filter' => true, 'marker' => true, 'script' => true, 'stop' => true,
    ];
    private const CONTAINERS = ['g' => true, 'a' => true, 'svg' => true, 'use' => true, 'switch' => true];
    private const SHAPES = [
        'rect' => true, 'circle' => true, 'ellipse' => true, 'line' => true,
        'polyline' => true, 'polygon' => true, 'path' => true,
    ];

    private PdfDoc $pdf;
    private Ref $pagesRef;
    private Ref $resRef;
    /** @var array<string,array<string,Ref>> */
    private array $res;
    /** @var array<string,int> */
    private array $counter = [];
    /** @var array<string,string> */
    private array $gsCache = [];
    /** @var array<string,array{name:string,w:int,h:int}> */
    private array $imgCache = [];
    /** @var array<int,array{name:string,ref:Ref,gids:array<int,int>}> face id -> entry */
    private array $fontMap = [];
    /** @var array<string,array{shRef:Ref,alphaName:?string}> */
    private array $shCache = [];
    private StyleSheet $sheet;
    /** @var array<string,El> */
    private array $ids = [];
    /** @var float[] */
    private array $vp = [794, 1123];
    /** @var array<int,array<string,mixed>> */
    private array $annots = [];
    private int $depth = 0;

    private FontRegistry $fonts;
    private TextLayout $layout;
    /** @var array<string,mixed> */
    private array $info;

    /**
     * @param array{fonts:FontRegistry,layout:TextLayout,info?:array<string,mixed>} $opts
     */
    public function __construct(array $opts)
    {
        $this->fonts = $opts['fonts'];
        $this->layout = $opts['layout'];
        $this->info = $opts['info'] ?? [];
    }

    private static function M(array $m): string
    {
        return implode(' ', array_map(fn ($v) => Format::num($v), $m));
    }

    /** @param array{r:int,g:int,b:int} $c */
    private static function col(array $c): string
    {
        return Format::num($c['r'] / 255) . ' ' . Format::num($c['g'] / 255) . ' ' . Format::num($c['b'] / 255);
    }

    /** @param float[]|null $a @param float[]|null $b @return float[]|null */
    private static function union(?array $a, ?array $b): ?array
    {
        if (!$a) {
            return $b;
        }
        if (!$b) {
            return $a;
        }

        return [min($a[0], $b[0]), min($a[1], $b[1]), max($a[2], $b[2]), max($a[3], $b[3])];
    }

    /** @param float[] $vb @return float[] */
    public static function viewBoxMatrix(array $vb, float $W, float $H, ?string $par = null): array
    {
        [$vx, $vy, $vw, $vh] = $vb;
        $p = preg_split('/\s+/', trim((string) ($par ?? 'xMidYMid meet'))) ?: [];
        if (($p[0] ?? '') === 'none') {
            return [$W / $vw, 0, 0, $H / $vh, -$vx * $W / $vw, -$vy * $H / $vh];
        }
        $slice = ($p[1] ?? '') === 'slice';
        $s = $slice ? max($W / $vw, $H / $vh) : min($W / $vw, $H / $vh);
        $al = $p[0] ?? 'xMidYMid';
        $tx = str_contains($al, 'xMin') ? 0 : (str_contains($al, 'xMax') ? $W - $vw * $s : ($W - $vw * $s) / 2);
        $ty = str_contains($al, 'YMin') ? 0 : (str_contains($al, 'YMax') ? $H - $vh * $s : ($H - $vh * $s) / 2);

        return [$s, 0, 0, $s, $tx - $vx * $s, $ty - $vy * $s];
    }

    /**
     * @param array<string,mixed> $st
     * @return array{c:array}|array{url:string,fallback:?array}|null
     */
    public static function parsePaint(mixed $v, array $st): ?array
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '' || $v === 'none') {
            return null;
        }
        if ($v === 'currentColor') {
            $c = Color::parse($st['color']);

            return $c ? ['c' => $c] : null;
        }
        if (preg_match('/^url\(\s*[\'"]?#([^)\'"]+)[\'"]?\s*\)\s*(.*)$/', $v, $m)) {
            return ['url' => $m[1], 'fallback' => $m[2] !== '' ? self::parsePaint($m[2], $st) : null];
        }
        $c = Color::parse($v);

        return $c ? ['c' => $c] : null;
    }

    /** @param El[] $pages */
    public function render(array $pages): string
    {
        $pdf = $this->pdf = new PdfDoc();
        $this->pagesRef = $pdf->alloc();
        $this->resRef = $pdf->alloc();
        $this->res = ['Font' => [], 'XObject' => [], 'ExtGState' => [], 'Pattern' => [], 'Shading' => []];
        $this->counter = [];
        $this->gsCache = [];
        $this->imgCache = [];
        $this->fontMap = [];
        $this->shCache = [];
        $refs = [];
        foreach ($pages as $p) {
            $refs[] = $this->renderPage($p);
        }
        $this->finishFonts();
        $res = ['ProcSet' => ['/PDF', '/Text', '/ImageB', '/ImageC', '/ImageI']];
        foreach ($this->res as $k => $v) {
            if (count($v)) {
                $res[$k] = $v;
            }
        }
        $pdf->set($this->resRef, $res);
        $pdf->set($this->pagesRef, ['Type' => '/Pages', 'Kids' => $refs, 'Count' => count($refs)]);
        $catalog = ['Type' => '/Catalog', 'Pages' => $this->pagesRef];
        if (!empty($this->info['title'])) {
            $catalog['ViewerPreferences'] = ['DisplayDocTitle' => true];
        }
        $root = $pdf->add($catalog);
        $i = $this->info;
        $d = $i['date'] ?? null;
        if ($d instanceof \DateTimeInterface) {
            $dt = $d;
        } elseif (is_int($d)) {
            $dt = (new \DateTimeImmutable('@' . $d));
        } elseif (is_string($d)) {
            $dt = new \DateTimeImmutable($d);
        } else {
            $dt = new \DateTimeImmutable('now');
        }
        $dt = $dt->setTimezone(new \DateTimeZone('UTC'));
        $info = [
            'Producer' => new PdfString('Folio'),
            'Creator' => new PdfString($i['creator'] ?? 'Folio'),
            'CreationDate' => new Raw('(D:' . $dt->format('YmdHis') . 'Z)'),
        ];
        foreach ([['title', 'Title'], ['author', 'Author'], ['subject', 'Subject'], ['keywords', 'Keywords']] as [$k, $key]) {
            if (!empty($i[$k])) {
                $info[$key] = new PdfString((string) $i[$k]);
            }
        }
        $infoRef = $pdf->add($info);
        $id = $i['id'] ?? bin2hex(random_bytes(16));

        return $pdf->build($root, $infoRef, $id);
    }

    private function name(string $prefix): string
    {
        $this->counter[$prefix] = ($this->counter[$prefix] ?? 0) + 1;

        return $prefix . $this->counter[$prefix];
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param float[] $m */
    private function cm(array &$cx, array $m): void
    {
        $cx['out'][] = self::M($m) . ' cm';
        $cx['ctm'] = Matrix::mul($cx['ctm'], $m);
    }

    private function renderPage(El $root): Ref
    {
        $this->sheet = new StyleSheet($root);
        $this->ids = [];
        $idx = function (El $e) use (&$idx) {
            if (isset($e->attrs['id'])) {
                $this->ids[$e->attrs['id']] = $e;
            }
            foreach ($e->els() as $c) {
                $idx($c);
            }
        };
        $idx($root);
        $vbA = isset($root->attrs['viewBox']) ? preg_split('/[\s,]+/', trim($root->attrs['viewBox'])) : null;
        $vb = null;
        if ($vbA && count($vbA) === 4) {
            $ok = true;
            $nums = [];
            foreach ($vbA as $x) {
                if (!is_numeric($x)) {
                    $ok = false;
                    break;
                }
                $nums[] = (float) $x;
            }
            if ($ok) {
                $vb = $nums;
            }
        }
        $wpx = isset($root->attrs['width'])
            ? Style::length($root->attrs['width'], 16, $vb ? $vb[2] : 794, 0)
            : ($vb ? $vb[2] : 794);
        $hpx = isset($root->attrs['height'])
            ? Style::length($root->attrs['height'], 16, $vb ? $vb[3] : 1123, 0)
            : ($vb ? $vb[3] : 1123);
        $W = $wpx * 0.75;
        $H = $hpx * 0.75;
        $cx = ['out' => [], 'ctm' => Matrix::IDENTITY, 'devBox' => [0, 0, $W, $H], 'page' => true];
        $this->cm($cx, [0.75, 0, 0, -0.75, 0, $H]);
        if ($vb) {
            $this->cm($cx, self::viewBoxMatrix($vb, $wpx, $hpx, $root->attrs['preserveAspectRatio'] ?? null));
        }
        $this->vp = $vb ? [$vb[2], $vb[3]] : [$wpx, $hpx];
        $this->annots = [];
        $st = Style::compute($root, Style::root(), $this->sheet);
        $this->drawChildren($cx, $root, $st);
        $contents = $this->pdf->add(new Stream([], implode("\n", $cx['out'])));
        $page = [
            'Type' => '/Page', 'Parent' => $this->pagesRef,
            'MediaBox' => [0, 0, $W, $H], 'Resources' => $this->resRef, 'Contents' => $contents,
        ];
        if (count($this->annots)) {
            $page['Annots'] = array_map(fn ($a) => $this->pdf->add($a), $this->annots);
        }

        return $this->pdf->add($page);
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function drawChildren(array &$cx, El $el, array $st): void
    {
        foreach ($el->children as $c) {
            if ($c instanceof El) {
                $this->drawEl($cx, $c, $st);
            }
        }
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $pst */
    private function drawEl(array &$cx, El $el, array $pst): void
    {
        $tag = $el->tag;
        if (isset(self::SKIP[$tag])) {
            return;
        }
        $isC = isset(self::CONTAINERS[$tag]);
        $isS = isset(self::SHAPES[$tag]);
        if (!$isC && !$isS && $tag !== 'text' && $tag !== 'image') {
            return;
        }
        $st = Style::compute($el, $pst, $this->sheet);
        if ($st['display'] === 'none') {
            return;
        }
        $m = Matrix::parseTransform($el->attrs['transform'] ?? null);
        $fillOn = (bool) self::parsePaint($st['fill'], $st);
        $strokeOn = $st['stroke-width'] > 0 && (bool) self::parsePaint($st['stroke'], $st);
        $group = $st['opacity'] < 1 && ($isC || ($isS && $fillOn && $strokeOn) || ($tag === 'text' && $strokeOn));
        $saved = $cx['ctm'];
        $cx['out'][] = 'q';
        if (!Matrix::isIdentity($m)) {
            $this->cm($cx, $m);
        }
        $this->applyClip($cx, $el, $st);
        if ($group) {
            $this->group($cx, (float) $st['opacity'], $el, $st, 1);
        } else {
            $this->drawBody($cx, $el, $st, (float) $st['opacity']);
        }
        $cx['ctm'] = $saved;
        $cx['out'][] = 'Q';
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function group(array &$cx, float $opacity, El $el, array $st, float $alpha): void
    {
        $box = Matrix::transformBox(Matrix::inverse($cx['ctm']), $cx['devBox']);
        $sub = ['out' => [], 'ctm' => Matrix::IDENTITY, 'devBox' => $box];
        $this->drawBody($sub, $el, $st, $alpha);
        $ref = $this->pdf->add(new Stream(
            ['Type' => '/XObject', 'Subtype' => '/Form', 'BBox' => $box, 'Group' => ['S' => '/Transparency'], 'Resources' => $this->resRef],
            implode("\n", $sub['out'])
        ));
        $n = $this->name('Fm');
        $this->res['XObject'][$n] = $ref;
        $cx['out'][] = 'q ' . $this->extgs($opacity, $opacity) . ' gs /' . $n . ' Do Q';
    }

    private function extgs(float $ca, float $CA, ?Ref $smask = null): string
    {
        $key = $ca . '|' . $CA . '|' . ($smask ? $smask->n : '');
        $n = $this->gsCache[$key] ?? null;
        if ($n === null) {
            $n = $this->name('GS');
            $d = ['Type' => '/ExtGState', 'ca' => $ca, 'CA' => $CA];
            if ($smask) {
                $d['SMask'] = ['Type' => '/Mask', 'S' => '/Luminosity', 'G' => $smask];
            }
            $this->res['ExtGState'][$n] = $this->pdf->add($d);
            $this->gsCache[$key] = $n;
        }

        return '/' . $n;
    }

    // ---- geometry --------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $st
     * @return array<int,array<string,mixed>>|null
     */
    private function shapeSegs(El $el, array $st): ?array
    {
        $em = (float) $st['font-size'];
        $a = $el->attrs;
        $L = fn ($v, $d = 0) => Style::length($v, $em, 0, $d);
        switch ($el->tag) {
            case 'rect':
                $w = $L($a['width'] ?? null);
                $h = $L($a['height'] ?? null);
                if ($w <= 0 || $h <= 0) {
                    return null;
                }

                return Geometry::rectSegs((float) $L($a['x'] ?? null), (float) $L($a['y'] ?? null), (float) $w, (float) $h, (float) $L($a['rx'] ?? null), (float) $L($a['ry'] ?? null));
            case 'circle':
                $r = $L($a['r'] ?? null);

                return $r > 0 ? Geometry::ellipseSegs((float) $L($a['cx'] ?? null), (float) $L($a['cy'] ?? null), (float) $r, (float) $r) : null;
            case 'ellipse':
                $rx = $L($a['rx'] ?? null);
                $ry = $L($a['ry'] ?? null);

                return ($rx > 0 && $ry > 0) ? Geometry::ellipseSegs((float) $L($a['cx'] ?? null), (float) $L($a['cy'] ?? null), (float) $rx, (float) $ry) : null;
            case 'line':
                return [
                    ['c' => 'M', 'x' => $L($a['x1'] ?? null), 'y' => $L($a['y1'] ?? null)],
                    ['c' => 'L', 'x' => $L($a['x2'] ?? null), 'y' => $L($a['y2'] ?? null)],
                ];
            case 'polyline':
                return Geometry::polySegs($a['points'] ?? null, false);
            case 'polygon':
                return Geometry::polySegs($a['points'] ?? null, true);
            case 'path':
                return Geometry::parsePathData($a['d'] ?? '');
            default:
                return null;
        }
    }

    /** @param array<int,array<string,mixed>> $segs */
    private function segsToOps(array $segs): string
    {
        $o = [];
        foreach ($segs as $s) {
            if ($s['c'] === 'M') {
                $o[] = Format::num($s['x']) . ' ' . Format::num($s['y']) . ' m';
            } elseif ($s['c'] === 'L') {
                $o[] = Format::num($s['x']) . ' ' . Format::num($s['y']) . ' l';
            } elseif ($s['c'] === 'C') {
                $o[] = Format::num($s['x1']) . ' ' . Format::num($s['y1']) . ' ' . Format::num($s['x2']) . ' ' . Format::num($s['y2']) . ' ' . Format::num($s['x']) . ' ' . Format::num($s['y']) . ' c';
            } else {
                $o[] = 'h';
            }
        }

        return implode(' ', $o);
    }

    /** @param array<string,mixed>|null $pst @return float[]|null */
    private function bboxOf(El $el, ?array $pst): ?array
    {
        $st = Style::compute($el, $pst, $this->sheet);
        if (isset(self::SHAPES[$el->tag])) {
            $s = $this->shapeSegs($el, $st);

            return $s ? Geometry::segsBox($s) : null;
        }
        if ($el->tag === 'text') {
            return $this->textBox($el, $st);
        }
        if ($el->tag === 'image') {
            $a = $el->attrs;
            $em = (float) $st['font-size'];
            $x = Style::length($a['x'] ?? null, $em);
            $y = Style::length($a['y'] ?? null, $em);

            return [$x, $y, $x + Style::length($a['width'] ?? null, $em), $y + Style::length($a['height'] ?? null, $em)];
        }
        if ($el->tag === 'use') {
            $t = $this->ids[substr($el->attrs['href'] ?? $el->attrs['xlink:href'] ?? ' ', 1)] ?? null;
            $b = $t ? $this->bboxOf($t, $st) : null;

            return $b ? Matrix::transformBox(Matrix::translate((float) Style::length($el->attrs['x'] ?? null), (float) Style::length($el->attrs['y'] ?? null)), $b) : null;
        }
        if (isset(self::CONTAINERS[$el->tag])) {
            $box = null;
            foreach ($el->els() as $c) {
                if (isset(self::SKIP[$c->tag])) {
                    continue;
                }
                $b = $this->bboxOf($c, $st);
                if ($b) {
                    $box = self::union($box, Matrix::transformBox(Matrix::parseTransform($c->attrs['transform'] ?? null), $b));
                }
            }

            return $box;
        }

        return null;
    }

    /** @param array<string,mixed> $st @return float[]|null */
    private function textBox(El $el, array $st): ?array
    {
        $box = null;
        foreach ($el->els() as $t) {
            if ($t->tag !== 'tspan') {
                continue;
            }
            $ts = Style::compute($t, $st, $this->sheet);
            $txt = $t->text();
            $m = $this->layout->metrics($ts);
            $x = (float) ($t->attrs['x'] ?? 0);
            $y = (float) ($t->attrs['y'] ?? 0);
            $box = self::union($box, [$x, $y - $m['asc'], $x + $this->layout->width($txt, $ts), $y + $m['desc']]);
        }

        return $box;
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function applyClip(array &$cx, El $el, array $st): void
    {
        if (!preg_match('/url\(\s*[\'"]?#([^)\'"]+)/', (string) ($st['clip-path'] ?? ''), $m)) {
            return;
        }
        $cp = $this->ids[$m[1]] ?? null;
        if (!$cp || $cp->tag !== 'clipPath') {
            return;
        }
        $cst = Style::compute($cp, $st, $this->sheet);
        $segs = [];
        $bboxUnits = ($cp->attrs['clipPathUnits'] ?? '') === 'objectBoundingBox';
        $tm = Matrix::parseTransform($cp->attrs['transform'] ?? null);
        if ($bboxUnits) {
            $b = $this->bboxOf($el, null);
            if (!$b) {
                return;
            }
            $tm = Matrix::mul($tm, [$b[2] - $b[0], 0, 0, $b[3] - $b[1], $b[0], $b[1]]);
        }
        foreach ($cp->els() as $c) {
            $s = $this->shapeSegs($c, Style::compute($c, $cst, $this->sheet));
            if ($s) {
                foreach (Geometry::transformSegs($s, Matrix::mul($tm, Matrix::parseTransform($c->attrs['transform'] ?? null))) as $sg) {
                    $segs[] = $sg;
                }
            }
        }
        if (!count($segs)) {
            $segs = [['c' => 'M', 'x' => 0, 'y' => 0], ['c' => 'L', 'x' => 0, 'y' => 0]];
        }
        $cx['out'][] = $this->segsToOps($segs) . ($cst['clip-rule'] === 'evenodd' ? ' W* n' : ' W n');
    }

    // ---- body dispatch -----------------------------------------------------------------------------

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function drawBody(array &$cx, El $el, array $st, float $alpha): void
    {
        $tag = $el->tag;
        if ($tag === 'g' || $tag === 'switch') {
            $this->drawChildren($cx, $el, $st);

            return;
        }
        if ($tag === 'a') {
            $href = $el->attrs['href'] ?? $el->attrs['xlink:href'] ?? null;
            if ($href && !empty($cx['page'])) {
                $b = $this->bboxOf($el, null);
                if ($b) {
                    $r = Matrix::transformBox($cx['ctm'], $b);
                    $esc = preg_replace('/[\\\\()]/', '\\\\$0', $href);
                    $this->annots[] = [
                        'Type' => '/Annot', 'Subtype' => '/Link', 'Rect' => $r,
                        'Border' => [0, 0, 0], 'A' => ['S' => '/URI', 'URI' => new Raw('(' . $esc . ')')],
                    ];
                }
            }
            $this->drawChildren($cx, $el, $st);

            return;
        }
        if ($tag === 'svg') {
            $this->drawNestedSvg($cx, $el, $st);

            return;
        }
        if ($tag === 'use') {
            $this->drawUse($cx, $el, $st);

            return;
        }
        if ($st['visibility'] === 'hidden' || $st['visibility'] === 'collapse') {
            return;
        }
        if ($tag === 'text') {
            $this->drawText($cx, $el, $st, $alpha);

            return;
        }
        if ($tag === 'image') {
            $this->drawImage($cx, $el, $st, $alpha);

            return;
        }
        $segs = $this->shapeSegs($el, $st);
        if ($segs && count($segs)) {
            $this->paintPath($cx, $segs, $st, $alpha);
        }
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function drawNestedSvg(array &$cx, El $el, array $st): void
    {
        $a = $el->attrs;
        $em = (float) $st['font-size'];
        $x = Style::length($a['x'] ?? null, $em);
        $y = Style::length($a['y'] ?? null, $em);
        $w = isset($a['width']) ? Style::length($a['width'], $em, $this->vp[0]) : $this->vp[0];
        $h = isset($a['height']) ? Style::length($a['height'], $em, $this->vp[1]) : $this->vp[1];
        $vbA = isset($a['viewBox']) ? preg_split('/[\s,]+/', trim($a['viewBox'])) : null;
        if (($a['overflow'] ?? '') !== 'visible') {
            $cx['out'][] = Format::num($x) . ' ' . Format::num($y) . ' ' . Format::num($w) . ' ' . Format::num($h) . ' re W n';
        }
        $m = Matrix::translate((float) $x, (float) $y);
        if ($vbA && count($vbA) === 4) {
            $m = Matrix::mul($m, self::viewBoxMatrix(array_map('floatval', $vbA), (float) $w, (float) $h, $a['preserveAspectRatio'] ?? null));
        }
        $this->cm($cx, $m);
        $this->drawChildren($cx, $el, $st);
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function drawUse(array &$cx, El $el, array $st): void
    {
        $h = $el->attrs['href'] ?? $el->attrs['xlink:href'] ?? null;
        $t = $h ? ($this->ids[substr($h, 1)] ?? null) : null;
        if (!$t) {
            return;
        }
        $this->depth++;
        if ($this->depth > 12) {
            $this->depth--;

            return;
        }
        $this->cm($cx, Matrix::translate((float) Style::length($el->attrs['x'] ?? null), (float) Style::length($el->attrs['y'] ?? null)));
        if ($t->tag === 'symbol') {
            $vbA = isset($t->attrs['viewBox']) ? preg_split('/[\s,]+/', trim($t->attrs['viewBox'])) : null;
            $nums = $vbA && count($vbA) === 4 ? array_map('floatval', $vbA) : null;
            $w = Style::length($el->attrs['width'] ?? $t->attrs['width'] ?? null, 16, $this->vp[0], $nums ? $nums[2] : 0);
            $hh = Style::length($el->attrs['height'] ?? $t->attrs['height'] ?? null, 16, $this->vp[1], $nums ? $nums[3] : 0);
            if ($nums && $w && $hh) {
                $this->cm($cx, self::viewBoxMatrix($nums, (float) $w, (float) $hh, $t->attrs['preserveAspectRatio'] ?? null));
            }
            $this->drawChildren($cx, $t, Style::compute($t, $st, $this->sheet));
        } else {
            $this->drawEl($cx, $t, $st);
        }
        $this->depth--;
    }

    // ---- painting ------------------------------------------------------------------------------------

    /** @param array<string,mixed> $st */
    private function strokeOps(array $st): string
    {
        $cap = ['butt' => 0, 'round' => 1, 'square' => 2][$st['stroke-linecap']] ?? 0;
        $join = ['miter' => 0, 'round' => 1, 'bevel' => 2][$st['stroke-linejoin']] ?? 0;
        $s = Format::num($st['stroke-width']) . ' w ' . $cap . ' J ' . $join . ' j ' . Format::num($st['stroke-miterlimit']) . ' M';
        $da = $st['stroke-dasharray'];
        if ($da && count($da) && array_sum(array_map(fn ($v) => $v > 0 ? 1 : 0, $da))) {
            if (count($da) % 2) {
                $da = array_merge($da, $da);
            }
            $s .= ' [' . implode(' ', array_map(fn ($v) => Format::num($v), $da)) . '] ' . Format::num($st['stroke-dashoffset']) . ' d';
        }

        return $s;
    }

    /**
     * @param array{c:array}|array{url:string,fallback:?array} $paint
     * @param float[]|null $bbox
     * @return array{a:float,smask?:?Ref}|null
     */
    private function setPaint(array &$cx, array $paint, ?array $bbox, bool $isStroke): ?array
    {
        $op = $isStroke ? 'RG' : 'rg';
        $cs = $isStroke ? 'CS' : 'cs';
        $sc = $isStroke ? 'SCN' : 'scn';
        if (isset($paint['c'])) {
            $cx['out'][] = self::col($paint['c']) . ' ' . $op;

            return ['a' => $paint['c']['a']];
        }
        $def = $this->ids[$paint['url']] ?? null;
        if ($def && ($def->tag === 'linearGradient' || $def->tag === 'radialGradient')) {
            $r = $this->gradient($cx, $def, $bbox);
            if ($r) {
                $cx['out'][] = '/Pattern ' . $cs . ' /' . $r['name'] . ' ' . $sc;

                return ['a' => 1, 'smask' => $r['smask']];
            }
        } elseif ($def && $def->tag === 'pattern') {
            $n = $this->tiling($cx, $def, $bbox);
            if ($n) {
                $cx['out'][] = '/Pattern ' . $cs . ' /' . $n . ' ' . $sc;

                return ['a' => 1];
            }
        }

        return ($paint['fallback'] ?? null) ? $this->setPaint($cx, $paint['fallback'], $bbox, $isStroke) : null;
    }

    /**
     * @param array{out:array,ctm:array,devBox:array,page?:bool} $cx
     * @param array<int,array<string,mixed>> $segs
     * @param array<string,mixed> $st
     * @param float[]|null $box
     */
    private function paintPath(array &$cx, array $segs, array $st, float $alpha, ?array $box = null): void
    {
        $fp = self::parsePaint($st['fill'], $st);
        $sw = $st['stroke-width'];
        $sp = $sw > 0 ? self::parsePaint($st['stroke'], $st) : null;
        if (!$fp && !$sp) {
            return;
        }
        $bbox = $box ?? Geometry::segsBox($segs);
        $ops = $this->segsToOps($segs);
        $fa = $st['fill-opacity'] * $alpha;
        $sa = $st['stroke-opacity'] * $alpha;
        $evenodd = $st['fill-rule'] === 'evenodd';
        if ($fp && isset($fp['c']) && $sp && isset($sp['c']) && abs($fp['c']['a'] * $fa - $sp['c']['a'] * $sa) < 1e-6) {
            $a = $fp['c']['a'] * $fa;
            $cx['out'][] = 'q';
            $this->setPaint($cx, $fp, $bbox, false);
            $this->setPaint($cx, $sp, $bbox, true);
            if ($a < 1) {
                $cx['out'][] = $this->extgs($a, $a) . ' gs';
            }
            $cx['out'][] = $this->strokeOps($st);
            $cx['out'][] = $ops;
            $cx['out'][] = $evenodd ? 'B*' : 'B';
            $cx['out'][] = 'Q';

            return;
        }
        if ($fp) {
            $cx['out'][] = 'q';
            $r = $this->setPaint($cx, $fp, $bbox, false);
            if ($r) {
                $a = $r['a'] * $fa;
                if ($a < 1 || !empty($r['smask'])) {
                    $cx['out'][] = $this->extgs($a, 1, $r['smask'] ?? null) . ' gs';
                }
                $cx['out'][] = $ops;
                $cx['out'][] = $evenodd ? 'f*' : 'f';
            }
            $cx['out'][] = 'Q';
        }
        if ($sp) {
            $cx['out'][] = 'q';
            $r = $this->setPaint($cx, $sp, $bbox, true);
            if ($r) {
                $a = $r['a'] * $sa;
                if ($a < 1 || !empty($r['smask'])) {
                    $cx['out'][] = $this->extgs(1, $a, $r['smask'] ?? null) . ' gs';
                }
                $cx['out'][] = $this->strokeOps($st);
                $cx['out'][] = $ops;
                $cx['out'][] = 'S';
            }
            $cx['out'][] = 'Q';
        }
    }

    // ---- gradients -----------------------------------------------------------------------------------

    /**
     * @param array{out:array,ctm:array,devBox:array,page?:bool} $cx
     * @param float[]|null $bbox
     * @return array{name:string,smask:?Ref}|null
     */
    private function gradient(array &$cx, El $def, ?array $bbox): ?array
    {
        $chain = [$def];
        $d = $def;
        for ($i = 0; $i < 8; $i++) {
            $h = $d->attrs['href'] ?? $d->attrs['xlink:href'] ?? null;
            $d = ($h && $h[0] === '#') ? ($this->ids[substr($h, 1)] ?? null) : null;
            if (!$d) {
                break;
            }
            $chain[] = $d;
        }
        $at = function ($k) use ($chain) {
            foreach ($chain as $e) {
                if (isset($e->attrs[$k])) {
                    return $e->attrs[$k];
                }
            }

            return null;
        };
        $bboxU = ($at('gradientUnits') ?? 'objectBoundingBox') !== 'userSpaceOnUse';
        $G = Matrix::parseTransform($at('gradientTransform'));
        if ($bboxU) {
            if (!$bbox || $bbox[2] - $bbox[0] <= 0 || $bbox[3] - $bbox[1] <= 0) {
                return null;
            }
            $G = Matrix::mul([$bbox[2] - $bbox[0], 0, 0, $bbox[3] - $bbox[1], $bbox[0], $bbox[1]], $G);
        }
        $key = $def->attrs['id'] ?? null;
        $ckey = $key !== null ? 'id:' . $key : 'el:' . spl_object_id($def);
        $sh = $this->shCache[$ckey] ?? null;
        if ($sh === null) {
            $stopsEl = null;
            foreach ($chain as $e) {
                foreach ($e->els() as $c) {
                    if ($c->tag === 'stop') {
                        $stopsEl = $e;
                        break 2;
                    }
                }
            }
            $stops = [];
            $stopEls = $stopsEl ? array_values(array_filter($stopsEl->els(), fn ($c) => $c->tag === 'stop')) : [];
            foreach ($stopEls as $s) {
                $ss = Style::compute($s, null, $this->sheet);
                $o = trim((string) ($s->attrs['offset'] ?? '0'));
                $off = str_ends_with($o, '%') ? ((float) $o) / 100 : (float) $o;
                $off = max(0, min(1, $off ?: 0));
                $sc = $ss['stop-color'] === 'currentColor' ? $ss['color'] : $ss['stop-color'];
                $c = Color::parse($sc) ?? ['r' => 0, 'g' => 0, 'b' => 0, 'a' => 1];
                $prevOff = count($stops) ? $stops[count($stops) - 1]['off'] : 0;
                $stops[] = ['off' => max($off, $prevOff), 'c' => $c, 'a' => $ss['stop-opacity'] * $c['a']];
            }
            if (!count($stops)) {
                return null;
            }
            if ($stops[0]['off'] > 0) {
                array_unshift($stops, array_merge($stops[0], ['off' => 0]));
            }
            if ($stops[count($stops) - 1]['off'] < 1) {
                $stops[] = array_merge($stops[count($stops) - 1], ['off' => 1]);
            }
            for ($i = 1; $i < count($stops); $i++) {
                if ($stops[$i]['off'] <= $stops[$i - 1]['off']) {
                    $stops[$i]['off'] = min(1, $stops[$i - 1]['off'] + 1e-6);
                }
            }
            $ref = function ($k, $dflt, $r) use ($at, $bboxU) {
                $v = (string) ($at($k) ?? $dflt);
                if (str_ends_with($v, '%')) {
                    return ((float) $v) / 100 * ($bboxU ? 1 : $r);
                }

                return $bboxU ? (float) $v : Style::length($v);
            };
            $vw = $this->vp[0];
            $vh = $this->vp[1];
            $vd = sqrt(($vw * $vw + $vh * $vh) / 2);
            if ($def->tag === 'linearGradient') {
                $type = 2;
                $coords = [$ref('x1', '0%', $vw), $ref('y1', '0%', $vh), $ref('x2', '100%', $vw), $ref('y2', '0%', $vh)];
            } else {
                $type = 3;
                $cxx = $ref('cx', '50%', $vw);
                $cyy = $ref('cy', '50%', $vh);
                $rr = $ref('r', '50%', $vd);
                $fx = $at('fx') !== null ? $ref('fx', '50%', $vw) : $cxx;
                $fy = $at('fy') !== null ? $ref('fy', '50%', $vh) : $cyy;
                $fr = $ref('fr', '0%', $vd);
                $coords = [$fx, $fy, $fr, $cxx, $cyy, $rr];
            }
            $fn = function ($comp) use ($stops) {
                if (count($stops) === 1) {
                    $v = $comp($stops[0]);

                    return ['FunctionType' => 2, 'Domain' => [0, 1], 'C0' => $v, 'C1' => $v, 'N' => 1];
                }
                $fns = [];
                $bounds = [];
                for ($i = 0; $i < count($stops) - 1; $i++) {
                    $fns[] = ['FunctionType' => 2, 'Domain' => [0, 1], 'C0' => $comp($stops[$i]), 'C1' => $comp($stops[$i + 1]), 'N' => 1];
                    if ($i > 0) {
                        $bounds[] = $stops[$i]['off'];
                    }
                }
                $enc = [];
                foreach ($fns as $_) {
                    $enc[] = 0;
                    $enc[] = 1;
                }

                return ['FunctionType' => 3, 'Domain' => [0, 1], 'Functions' => $fns, 'Bounds' => $bounds, 'Encode' => $enc];
            };
            $hasAlpha = false;
            foreach ($stops as $s) {
                if ($s['a'] < 1) {
                    $hasAlpha = true;
                    break;
                }
            }
            $shRef = $this->pdf->add([
                'ShadingType' => $type, 'ColorSpace' => '/DeviceRGB', 'Coords' => $coords,
                'Function' => $fn(fn ($s) => [$s['c']['r'] / 255, $s['c']['g'] / 255, $s['c']['b'] / 255]),
                'Extend' => [true, true],
            ]);
            $alphaName = null;
            if ($hasAlpha) {
                $aRef = $this->pdf->add([
                    'ShadingType' => $type, 'ColorSpace' => '/DeviceGray', 'Coords' => $coords,
                    'Function' => $fn(fn ($s) => [$s['a']]),
                    'Extend' => [true, true],
                ]);
                $alphaName = $this->name('Sh');
                $this->res['Shading'][$alphaName] = $aRef;
            }
            $sh = ['shRef' => $shRef, 'alphaName' => $alphaName];
            $this->shCache[$ckey] = $sh;
        }
        $pat = $this->pdf->add([
            'Type' => '/Pattern', 'PatternType' => 2, 'Shading' => $sh['shRef'],
            'Matrix' => Matrix::mul($cx['ctm'], $G),
        ]);
        $name = $this->name('P');
        $this->res['Pattern'][$name] = $pat;
        $smask = null;
        if ($sh['alphaName']) {
            $box = Matrix::transformBox(Matrix::inverse($cx['ctm']), $cx['devBox']);
            $smask = $this->pdf->add(new Stream(
                [
                    'Type' => '/XObject', 'Subtype' => '/Form', 'BBox' => $box,
                    'Group' => ['S' => '/Transparency', 'CS' => '/DeviceGray'],
                    'Resources' => $this->resRef,
                ],
                'q ' . self::M($G) . ' cm /' . $sh['alphaName'] . ' sh Q'
            ));
        }

        return ['name' => $name, 'smask' => $smask];
    }

    /**
     * @param array{out:array,ctm:array,devBox:array,page?:bool} $cx
     * @param float[]|null $bbox
     */
    private function tiling(array &$cx, El $def, ?array $bbox): ?string
    {
        $a = $def->attrs;
        $bboxU = ($a['patternUnits'] ?? 'objectBoundingBox') !== 'userSpaceOnUse';
        $f = function ($k, $r) use ($a, $bboxU) {
            $v = (string) ($a[$k] ?? '0');
            if (str_ends_with($v, '%')) {
                return ((float) $v) / 100 * ($bboxU ? $r : 1);
            }

            return $bboxU ? ((float) $v) * $r : Style::length($v);
        };
        if ($bboxU) {
            if (!$bbox) {
                return null;
            }
            $bw = $bbox[2] - $bbox[0];
            $bh = $bbox[3] - $bbox[1];
            $x = $bbox[0] + $f('x', $bw);
            $y = $bbox[1] + $f('y', $bh);
            $w = $f('width', $bw);
            $h = $f('height', $bh);
        } else {
            $x = $f('x', 1);
            $y = $f('y', 1);
            $w = $f('width', 1);
            $h = $f('height', 1);
        }
        if (!($w > 0 && $h > 0)) {
            return null;
        }
        $T = Matrix::mul(Matrix::mul($cx['ctm'], Matrix::parseTransform($a['patternTransform'] ?? null)), Matrix::translate($x, $y));
        $sub = ['out' => [], 'ctm' => Matrix::IDENTITY, 'devBox' => [0, 0, $w, $h]];
        $sub['out'][] = '0 0 ' . Format::num($w) . ' ' . Format::num($h) . ' re W n';
        $this->drawChildren($sub, $def, Style::compute($def, Style::root(), $this->sheet));
        $ref = $this->pdf->add(new Stream(
            [
                'Type' => '/Pattern', 'PatternType' => 1, 'PaintType' => 1, 'TilingType' => 1,
                'BBox' => [0, 0, $w, $h], 'XStep' => $w, 'YStep' => $h,
                'Resources' => $this->resRef, 'Matrix' => $T,
            ],
            implode("\n", $sub['out'])
        ));
        $n = $this->name('P');
        $this->res['Pattern'][$n] = $ref;

        return $n;
    }

    // ---- images ------------------------------------------------------------------------------------

    /** @return array{name:string,w:int,h:int} */
    private function getImage(string $href): array
    {
        $key = Bytes::hash($href);
        $im = $this->imgCache[$key] ?? null;
        if ($im) {
            return $im;
        }
        $bytes = Images::loadImageBytes($href);
        $kind = Images::sniff($bytes);
        $smaskRef = null;
        if ($kind === 'jpeg') {
            $j = Images::parseJPEG($bytes);
            $w = $j['width'];
            $h = $j['height'];
            $dict = [
                'Width' => $w, 'Height' => $h, 'BitsPerComponent' => 8, 'Filter' => '/DCTDecode',
                'ColorSpace' => $j['comps'] === 1 ? '/DeviceGray' : ($j['comps'] === 4 ? '/DeviceCMYK' : '/DeviceRGB'),
            ];
            if ($j['comps'] === 4 && $j['adobe']) {
                $dict['Decode'] = [1, 0, 1, 0, 1, 0, 1, 0];
            }
            $data = $bytes;
        } elseif ($kind === 'png') {
            $p = Images::pngToPDF(Images::parsePNG($bytes));
            $w = $p['dict']['Width'];
            $h = $p['dict']['Height'];
            $dict = $p['dict'];
            $data = $p['data'];
            if (isset($p['smask'])) {
                $smaskRef = $this->pdf->add(new Stream(
                    array_merge(['Type' => '/XObject', 'Subtype' => '/Image'], $p['smask']['dict']),
                    $p['smask']['data'],
                    false
                ));
            }
        } else {
            throw new \RuntimeException('Unsupported image format (use PNG or JPEG; embedded SVG images are not supported)');
        }
        if ($smaskRef) {
            $dict['SMask'] = $smaskRef;
        }
        $ref = $this->pdf->add(new Stream(
            array_merge(['Type' => '/XObject', 'Subtype' => '/Image'], $dict),
            $data,
            false
        ));
        $name = $this->name('Im');
        $this->res['XObject'][$name] = $ref;
        $im = ['name' => $name, 'w' => $w, 'h' => $h];
        $this->imgCache[$key] = $im;

        return $im;
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function drawImage(array &$cx, El $el, array $st, float $alpha): void
    {
        $href = $el->attrs['href'] ?? $el->attrs['xlink:href'] ?? null;
        if (!$href) {
            return;
        }
        $im = $this->getImage($href);
        $em = (float) $st['font-size'];
        $x = (float) Style::length($el->attrs['x'] ?? null, $em);
        $y = (float) Style::length($el->attrs['y'] ?? null, $em);
        $w = isset($el->attrs['width']) ? (float) Style::length($el->attrs['width'], $em) : $im['w'];
        $h = isset($el->attrs['height']) ? (float) Style::length($el->attrs['height'], $em) : $im['h'];
        $par = $el->attrs['preserveAspectRatio'] ?? 'xMidYMid meet';
        $vm = self::viewBoxMatrix([0, 0, $im['w'], $im['h']], $w, $h, $par);
        $cx['out'][] = 'q';
        if (str_contains($par, 'slice')) {
            $cx['out'][] = Format::num($x) . ' ' . Format::num($y) . ' ' . Format::num($w) . ' ' . Format::num($h) . ' re W n';
        }
        if ($alpha < 1) {
            $cx['out'][] = $this->extgs($alpha, $alpha) . ' gs';
        }
        $cx['out'][] = self::M(Matrix::mul(Matrix::mul(Matrix::translate($x, $y), $vm), [$im['w'], 0, 0, -$im['h'], 0, $im['h']])) . ' cm /' . $im['name'] . ' Do Q';
    }

    // ---- text ----------------------------------------------------------------------------------------

    /** @return array{name:string,ref:Ref,gids:array<int,int>} */
    private function &fontFor(Face $face): array
    {
        if (!isset($this->fontMap[$face->id])) {
            $entry = ['name' => $this->name('F'), 'ref' => $this->pdf->alloc(), 'gids' => [], 'face' => $face];
            $this->res['Font'][$entry['name']] = $entry['ref'];
            $this->fontMap[$face->id] = $entry;
        }

        return $this->fontMap[$face->id];
    }

    /** @param array{out:array,ctm:array,devBox:array,page?:bool} $cx @param array<string,mixed> $st */
    private function drawText(array &$cx, El $el, array $st, float $alpha): void
    {
        $tsp = array_values(array_filter($el->els(), fn ($t) => $t->tag === 'tspan'));
        if (!count($tsp)) {
            return;
        }
        $box = $this->textBox($el, $st);
        foreach ($tsp as $t) {
            $ts = Style::compute($t, $st, $this->sheet);
            $text = $t->text();
            if ($text === '' || $ts['visibility'] === 'hidden') {
                continue;
            }
            $fp = self::parsePaint($ts['fill'], $ts);
            $sw = $ts['stroke-width'];
            $sp = $sw > 0 ? self::parsePaint($ts['stroke'], $ts) : null;
            if (!$fp && !$sp) {
                continue;
            }
            $face = $this->layout->face($ts, $text);
            $font = &$this->fontFor($face);
            $f = $face->font;
            $fs = (float) $ts['font-size'];
            $upm = $f->unitsPerEm;
            $x = (float) ($t->attrs['x'] ?? 0);
            $y = (float) ($t->attrs['y'] ?? 0);
            $parts = [];
            $hx = '';
            $prev = -1;
            $prevSp = false;
            foreach (\Folio\Util\Chars::each($text) as [$ch, $cp]) {
                $cp = FontRegistry::normalizeCp($cp);
                $g = $f->glyphIndex($cp);
                $adj = 0;
                if ($prev >= 0 && $this->layout->kerning) {
                    $adj -= $f->kerning($prev, $g) * 1000 / $upm;
                }
                if ($prevSp && $ts['word-spacing']) {
                    $adj -= $ts['word-spacing'] * 1000 / $fs;
                }
                if ($adj) {
                    if ($hx !== '') {
                        $parts[] = '<' . $hx . '>';
                        $hx = '';
                    }
                    $parts[] = Format::num($adj);
                }
                $hx .= str_pad(dechex($g), 4, '0', STR_PAD_LEFT);
                if (!isset($font['gids'][$g])) {
                    $font['gids'][$g] = $cp;
                }
                $prev = $g;
                $prevSp = $cp === 32 || $cp === 160;
            }
            if ($hx !== '') {
                $parts[] = '<' . $hx . '>';
            }
            $cx['out'][] = 'q';
            $fa = 1;
            $sa = 1;
            $smask = null;
            if ($fp) {
                $r = $this->setPaint($cx, $fp, $box, false);
                if ($r) {
                    $fa = $r['a'] * $ts['fill-opacity'] * $alpha;
                    $smask = $r['smask'] ?? null;
                }
            }
            if ($sp) {
                $r = $this->setPaint($cx, $sp, $box, true);
                if ($r) {
                    $sa = $r['a'] * $ts['stroke-opacity'] * $alpha;
                    $smask = $smask ?? ($r['smask'] ?? null);
                }
            }
            if ($fa < 1 || $sa < 1 || $smask) {
                $cx['out'][] = $this->extgs($fa, $sa, $smask) . ' gs';
            }
            if ($sp) {
                $cx['out'][] = Format::num($sw) . ' w';
            }
            $tr = $fp && $sp ? 2 : ($sp ? 1 : 0);
            $ls = $ts['letter-spacing'];
            $cx['out'][] = 'BT /' . $font['name'] . ' ' . Format::num($fs) . ' Tf ' . $tr . ' Tr'
                . ($ls ? ' ' . Format::num($ls) . ' Tc' : '')
                . ' 1 0 0 -1 ' . Format::num($x) . ' ' . Format::num($y)
                . ' Tm [' . implode('', $parts) . '] TJ ET';
            unset($font);
            $deco = $ts['text-decoration'] ?? '';
            if ($fp && preg_match('/underline|line-through/', $deco)) {
                $w = $this->layout->width($text, $ts);
                $k = $fs / $upm;
                $th = max(0.5, $f->underlineThickness * $k);
                if (str_contains($deco, 'underline')) {
                    $cx['out'][] = Format::num($x) . ' ' . Format::num($y - $f->underlinePosition * $k - $th / 2) . ' ' . Format::num($w) . ' ' . Format::num($th) . ' re f';
                }
                if (str_contains($deco, 'line-through')) {
                    $cx['out'][] = Format::num($x) . ' ' . Format::num($y - $f->xHeight * $k * 0.55 - $th / 2) . ' ' . Format::num($w) . ' ' . Format::num($th) . ' re f';
                }
            }
            $cx['out'][] = 'Q';
        }
    }

    private function finishFonts(): void
    {
        $pdf = $this->pdf;
        $idx = 0;
        foreach ($this->fontMap as $fo) {
            $face = $fo['face'];
            $font = $face->font;
            $upm = $font->unitsPerEm;
            $k = 1000 / $upm;
            $gids = array_keys($fo['gids']);
            sort($gids);
            $tag = '';
            $nn = $idx++ * 7919 + 17;
            for ($i = 0; $i < 6; $i++) {
                $tag .= chr(65 + ($nn % 26));
                $nn = (int) floor($nn / 26) + $i * 3 + 1;
            }
            $wname = [
                100 => 'Thin', 200 => 'ExtraLight', 300 => 'Light', 400 => 'Regular',
                500 => 'Medium', 600 => 'SemiBold', 700 => 'Bold', 800 => 'ExtraBold', 900 => 'Black',
            ][(int) round($face->weight / 100) * 100] ?? 'Regular';
            $ps = $tag . '+' . preg_replace('/[^A-Za-z0-9]/', '', $face->family) . '-' . $wname . ($face->style !== 'normal' ? 'Italic' : '');
            $desc = [
                'Type' => '/FontDescriptor', 'FontName' => '/' . $ps,
                'Flags' => 4 | ($font->isItalic ? 64 : 0), 'ItalicAngle' => $font->italicAngle,
                'Ascent' => (int) Fmt::round($font->ascent * $k),
                'Descent' => -(int) Fmt::round($font->descent * $k),
                'CapHeight' => (int) Fmt::round($font->capHeight * $k),
                'StemV' => $font->isBold ? 140 : 80,
                'FontBBox' => array_map(fn ($v) => (int) Fmt::round($v * $k), $font->bbox),
            ];
            $sub = 'CIDFontType2';
            if ($font->isCFF) {
                $desc['FontFile3'] = $pdf->add(new Stream(['Subtype' => '/OpenType'], $font->data));
                $sub = 'CIDFontType0';
            } else {
                $s = $font->subset($gids);
                $desc['FontFile2'] = $pdf->add(new Stream(['Length1' => strlen($s)], $s));
            }
            $W = [];
            foreach ($gids as $g) {
                $W[] = $g;
                $W[] = [(int) Fmt::round($font->advance($g) * $k * 10) / 10];
            }
            $cid = [
                'Type' => '/Font', 'Subtype' => '/' . $sub, 'BaseFont' => '/' . $ps,
                'CIDSystemInfo' => ['Registry' => new Raw('(Adobe)'), 'Ordering' => new Raw('(Identity)'), 'Supplement' => 0],
                'FontDescriptor' => $pdf->add($desc), 'DW' => 1000, 'W' => $W,
            ];
            if (!$font->isCFF) {
                $cid['CIDToGIDMap'] = '/Identity';
            }
            $u16 = function ($cp) {
                if ($cp > 0xFFFF) {
                    return str_pad(dechex(((($cp - 0x10000) >> 10) + 0xD800)), 4, '0', STR_PAD_LEFT)
                        . str_pad(dechex((($cp - 0x10000) & 1023) + 0xDC00), 4, '0', STR_PAD_LEFT);
                }

                return str_pad(dechex($cp), 4, '0', STR_PAD_LEFT);
            };
            $cm = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
            $chunks = array_chunk($gids, 100);
            foreach ($chunks as $ch) {
                $lines = [];
                foreach ($ch as $g) {
                    $lines[] = '<' . str_pad(dechex($g), 4, '0', STR_PAD_LEFT) . '> <' . $u16($fo['gids'][$g]) . '>';
                }
                $cm .= count($ch) . " beginbfchar\n" . implode("\n", $lines) . "\nendbfchar\n";
            }
            $cm .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
            $pdf->set($fo['ref'], [
                'Type' => '/Font', 'Subtype' => '/Type0', 'BaseFont' => '/' . $ps,
                'Encoding' => '/Identity-H', 'DescendantFonts' => [$pdf->add($cid)],
                'ToUnicode' => $pdf->add(new Stream([], $cm)),
            ]);
        }
    }
}
