<?php

declare(strict_types=1);

// Folio PHP test suite — zero dependencies.
// Usage: php tests/run.php [--filter=substring]

date_default_timezone_set('UTC');

require __DIR__ . '/bootstrap.php';

use Folio\Binder;
use Folio\DocOptions;
use Folio\Builder\Canvas;
use Folio\Builder\Page;
use Folio\El;
use Folio\Folio;
use Folio\Font\Registry;
use Folio\Font\TTFont;
use Folio\Pdf\Doc as PdfDoc;
use Folio\Pdf\Format as PdfFormat;
use Folio\Pdf\PdfString;
use Folio\Pdf\Raw;
use Folio\Pdf\Ref;
use Folio\Pdf\Stream as PdfStream;
use Folio\Render\Geometry;
use Folio\Render\Images;
use Folio\Spec;
use Folio\Style;
use Folio\StyleSheet;
use Folio\Templates\Kit;
use Folio\Tests\Support\Pdf as PdfCheck;
use Folio\TextLayout;
use Folio\Util\Bytes;
use Folio\Util\Chars;
use Folio\Util\Color;
use Folio\Util\Fmt;
use Folio\Util\Matrix;
use Folio\Util\Zlib;

$ROOT = dirname(__DIR__);
$FONTS = $ROOT . '/resources/fonts/';
$FIX = __DIR__ . '/fixtures/';
$DIFF = __DIR__ . '/diff/';

$pass = 0;
$fail = 0;
$only = null;
foreach ($argv ?? [] as $a) {
    if (str_starts_with($a, '--filter=')) {
        $only = substr($a, strlen('--filter='));
    }
}

function check(string $label, callable $fn): void
{
    global $pass, $fail, $only;
    if ($only !== null && !str_contains($label, $only)) {
        return;
    }
    try {
        $fn();
        $pass++;
    } catch (Throwable $e) {
        $fail++;
        echo "FAIL $label\n  " . str_replace("\n", "\n  ", $e->getMessage()) . "\n";
    }
}

function fmtv(mixed $v): string
{
    $s = var_export($v, true);

    return strlen($s) > 800 ? substr($s, 0, 800) . '…' : $s;
}

function eq(string $label, mixed $got, mixed $want): void
{
    check($label, function () use ($got, $want) {
        if ($got !== $want) {
            throw new RuntimeException('got ' . fmtv($got) . ' want ' . fmtv($want));
        }
    });
}

/** Canonicalize for comparison with JS-produced JSON (key order + -0 + 0.0). */
function canon(mixed $v): mixed
{
    if (is_array($v)) {
        if (!array_is_list($v)) {
            ksort($v);
        }
        foreach ($v as $k => $x) {
            $v[$k] = canon($x);
        }

        return $v;
    }
    if (is_float($v)) {
        if (is_nan($v)) {
            return 'NaN!';
        }
        if (!is_finite($v)) {
            return $v > 0 ? 'INF!' : '-INF!';
        }
        if ($v == 0) {
            return 0;
        }
        if (abs($v) < 1e15 && $v == (int) $v) {
            return (int) $v;
        }

        return $v;
    }

    return $v;
}

function eqJson(string $label, mixed $got, string $wantJson): void
{
    check($label, function () use ($got, $wantJson) {
        $g = canon($got);
        $w = canon(json_decode($wantJson, true));
        if ($g !== $w) {
            throw new RuntimeException('got ' . substr(json_encode($g), 0, 600) . ' want ' . substr(json_encode($w), 0, 600));
        }
    });
}

function ok(string $label, bool $cond, string $extra = ''): void
{
    check($label, function () use ($cond, $extra) {
        if (!$cond) {
            throw new RuntimeException('assertion failed' . ($extra !== '' ? " ($extra)" : ''));
        }
    });
}

function throws(string $label, callable $fn, ?string $msgPart = null): void
{
    check($label, function () use ($fn, $msgPart) {
        try {
            $fn();
        } catch (Throwable $e) {
            if ($msgPart !== null && !str_contains($e->getMessage(), $msgPart)) {
                throw new RuntimeException('wrong message: ' . $e->getMessage());
            }

            return;
        }
        throw new RuntimeException('did not throw');
    });
}

// ---------------------------------------------------------------- Fmt ---

check('fmt/tofixed-corpus', function () use ($DIFF) {
    $cases = array_values(array_filter(explode("\n", file_get_contents($DIFF . 'tofixed_cases.txt')), fn ($l) => $l !== ''));
    $exp = array_values(array_filter(explode("\n", file_get_contents($DIFF . 'tofixed_expected.txt')), fn ($l) => $l !== ''));
    if (count($cases) !== 3215 || count($exp) !== 3215) {
        throw new RuntimeException('corpus size changed: ' . count($cases) . '/' . count($exp));
    }
    $bad = 0;
    $first = '';
    foreach ($cases as $i => $line) {
        [$v, $n] = explode('|', $line);
        $got = Fmt::toFixed((float) $v, (int) $n);
        if ($got !== $exp[$i]) {
            $bad++;
            if ($first === '') {
                $first = "$line => $got (want {$exp[$i]})";
            }
        }
    }
    if ($bad) {
        throw new RuntimeException("$bad mismatches, first: $first");
    }
});

eq('fmt/tofixed-nan', Fmt::toFixed(NAN, 2), 'NaN');
eq('fmt/tofixed-inf', Fmt::toFixed(INF, 0), 'Infinity');
eq('fmt/tofixed-ninf', Fmt::toFixed(-INF, 3), '-Infinity');
eq('fmt/tofixed-negzero', Fmt::toFixed(-0.0, 2), '0.00');
eq('fmt/tofixed-2675', Fmt::toFixed(2.675, 2), '2.67');
eq('fmt/tofixed-1005', Fmt::toFixed(1.005, 2), '1.00');
eq('fmt/tofixed-half-up', Fmt::toFixed(0.5, 0), '1');
eq('fmt/tofixed-half-neg', Fmt::toFixed(-0.5, 0), '-1');
eq('fmt/tofixed-1e21', Fmt::toFixed(1e21, 2), '1e+21');
eq('fmt/tofixed-pad', Fmt::toFixed(123.456, 5), '123.45600');
eq('fmt/fmt', Fmt::fmt(1.23456), '1.235');
eq('fmt/fmt-int', Fmt::fmt(2), '2');
eq('fmt/fmt-neg', Fmt::fmt(-0.0001), '-0');
eq('fmt/fmt2', Fmt::fmt2(1.234), '1.23');
eq('fmt/str-float', Fmt::str(0.1 + 0.2), '0.30000000000000004');
eq('fmt/str-exp', Fmt::str(1e21), '1e+21');
eq('fmt/str-negzero', Fmt::str(-0.0), '0');
eq('fmt/str-int', Fmt::str(5.0), '5');
eq('fmt/jsString', Fmt::jsString([1, 'a', null, true]), '1,a,,true');
eq('fmt/jsString-null', Fmt::jsString(null), 'null');
eq('fmt/parseFloat', Fmt::parseFloat('12.5px'), 12.5);
ok('fmt/parseFloat-nan', is_nan(Fmt::parseFloat('abc')));
eq('fmt/parseFloat-exp', Fmt::parseFloat('  -3.2e2x'), -320.0);
eq('fmt/toNumber-hex', Fmt::toNumber('0x10'), 16.0);
eq('fmt/toNumber-bin', Fmt::toNumber('0b101'), 5.0);
eq('fmt/toNumber-empty', Fmt::toNumber(''), 0.0);
eq('fmt/toNumber-inf', Fmt::toNumber('Infinity'), INF);
eq('fmt/toNumber-arr', Fmt::toNumber([5]), 5.0);
eq('fmt/toNumber-null', Fmt::toNumber(null), 0.0);
ok('fmt/toNumber-nan', is_nan(Fmt::toNumber('12abc')));
eq('fmt/toInt32', Fmt::toInt32(5.7), 5);
eq('fmt/toInt32-str', Fmt::toInt32('7'), 7);
eq('fmt/toInt32-wrap', Fmt::toInt32(4294967296), 0);
eq('fmt/toInt32-neg', Fmt::toInt32(-1), -1);
eq('fmt/round-up', Fmt::round(2.5), 3.0);
eq('fmt/round-neg', Fmt::round(-2.5), -2.0);

// ------------------------------------------------- Color/Matrix/etc ---

eq('color/short', Color::parse('#fff'), ['r' => 255, 'g' => 255, 'b' => 255, 'a' => 1]);
eq('color/alpha-hex', Color::parse('#12345678'), ['r' => 18, 'g' => 52, 'b' => 86, 'a' => 0.47058823529411764]);
eq('color/rgba', Color::parse('rgba(1,2,3,0.5)'), ['r' => 1, 'g' => 2, 'b' => 3, 'a' => 0.5]);
eq('color/hsl', Color::parse('hsl(120,100%,25%)'), ['r' => 0, 'g' => 128, 'b' => 0, 'a' => 1]);
eq('color/named', Color::parse('rebeccapurple'), ['r' => 102, 'g' => 51, 'b' => 153, 'a' => 1]);
eq('color/transparent', Color::parse('transparent'), ['r' => 0, 'g' => 0, 'b' => 0, 'a' => 0]);
eq('color/none', Color::parse('none'), null);
eq('color/bogus', Color::parse('bogus'), null);
eq('color/toHex', Color::toHex(['r' => 1, 'g' => 2, 'b' => 3]), '#010203');

eqJson('matrix/mul', Matrix::mul([1, 2, 3, 4, 5, 6], [7, 8, 9, 10, 11, 12]), '[31,46,39,58,52,76]');
eqJson('matrix/rotate30', Matrix::rotate(30), '[0.8660254037844387,0.49999999999999994,-0.49999999999999994,0.8660254037844387,0,0]');
eqJson('matrix/rotate45c', Matrix::rotate(45, 10, 20), '[0.7071067811865476,0.7071067811865475,-0.7071067811865475,0.7071067811865476,17.071067811865476,-1.2132034355964265]');
eqJson('matrix/skewX', Matrix::skewX(15), '[1,0,0.2679491924311227,1,0,0]');
eqJson('matrix/inverse', Matrix::inverse([2, 0, 0, 4, 10, 20]), '[0.5,0,0,0.25,-5,-5]');
eqJson('matrix/apply', Matrix::apply([2, 0, 0, 4, 10, 20], 3, 5), '[16,40]');
eqJson('matrix/transformBox', Matrix::transformBox(Matrix::rotate(30), [0, 0, 100, 50]), '[-24.999999999999996,0,86.60254037844388,93.30127018922192]');
eqJson('matrix/parseTransform', Matrix::parseTransform('translate(10,20) rotate(45) scale(2)'), '[1.4142135623730951,1.414213562373095,-1.414213562373095,1.4142135623730951,10,20]');
eqJson('matrix/parseTransform-bad', Matrix::parseTransform('bogus('), '[1,0,0,1,0,0]');
eq('matrix/isIdentity', [Matrix::isIdentity([1, 0, 0, 1, 0, 0]), Matrix::isIdentity([1, 0, 0, 1, 0, 1])], [true, false]);
eq('matrix/translate-y', Matrix::translate(5), [1, 0, 0, 1, 5.0, 0.0]);
eq('matrix/scale-uniform', Matrix::scale(3), [3.0, 0, 0, 3.0, 0, 0]);

eq('bytes/base64', Bytes::toBase64('hello'), 'aGVsbG8=');
eq('bytes/fromBase64-ws', Bytes::fromBase64("aGVs\nbG8= "), 'hello');
eq('bytes/hex', Bytes::hex('AB'), '4142');
eq('bytes/hash', Bytes::hash('hello'), '4f9f2cab:5');
eq('bytes/hash-empty', Bytes::hash(''), '811c9dc5:0');
eq('bytes/concat', Bytes::concat(['a', 'b']), 'ab');
eq('bytes/latin1', Bytes::latin1('ABC'), 'ABC');

eq('chars/each', iterator_to_array(Chars::each("A\xF0\x9F\x98\x80")), [['A', 65], ["\xF0\x9F\x98\x80", 128512]]);
eq('chars/length', Chars::length("A\xF0\x9F\x98\x80"), 2);
eq('chars/ord', Chars::ord("\xF0\x9F\x98\x80"), 128512);
eq('chars/chr', Chars::chr(65), 'A');
eq('chars/split', Chars::split('ab'), ['a', 'b']);

eq('zlib/roundtrip', Zlib::inflate(Zlib::deflate('hello hello hello hello')), 'hello hello hello hello');
eq('zlib/header', substr(Zlib::deflate(str_repeat('a', 100)), 0, 1), "\x78");

// ---------------------------------------------------------------- El ---

check('el/parse', function () {
    $el = El::parse('<svg width="10"><rect x="1"/></svg>');
    eq('el/parse-tag', $el->tag, 'svg');
    eq('el/parse-attr', $el->attrs, ['width' => '10']);
    eq('el/parse-child', $el->els()[0]->tag, 'rect');
});
eq('el/entities', El::parse('<t>a&amp;&#65;&#x42;&nbsp;&unknown;</t>')->text(), "a&AB\xC2\xA0&unknown;");
check('el/comments-pi', function () {
    $el = El::parse('<a><!--c--><?p?><b/></a>');
    eq('el/comments-pi-kids', array_map(fn ($e) => $e->tag, $el->els()), ['b']);
});
eq('el/cdata', El::parse('<a><![CDATA[<b>&]]></a>')->text(), '<b>&');
eq('el/quotes', El::parse("<a x='1' y=\"2\"/>")->attrs, ['x' => '1', 'y' => '2']);
eq('el/serialize-esc', El::serialize(new El('text', ['x' => '1'], ['a<b>&'])), '<text x="1">a&lt;b&gt;&amp;</text>');
eq('el/serialize-empty', El::serialize(new El('rect', ['x' => '1'])), '<rect x="1"/>');
eq('el/serialize-style', El::serialize(new El('style', [], ['a>b'])), '<style>a>b</style>');
eq('el/serialize-attr', El::serialize(new El('a', ['t' => 'a"b'])), '<a t="a&quot;b"/>');
check('el/find-clone', function () {
    $el = El::parse('<svg><g id="x"><rect/></g></svg>');
    eq('el/find', $el->find('x')->tag, 'g');
    eq('el/find-miss', $el->find('zz'), null);
    $c = $el->clone();
    $c->find('x')->attrs['id'] = 'y';
    eq('el/clone-deep', $el->find('x')->tag, 'g');
});
check('el/accessors', function () {
    $e = new El('g');
    eq('el/get-def', $e->get('a', 'd'), 'd');
    $e->set('a', '1');
    ok('el/has', $e->has('a'));
    $e->set('a', null);
    ok('el/unset', !$e->has('a'));
    $e->append('t', new El('b'), null);
    eq('el/append', count($e->children), 2);
    eq('el/text', (new El('g', [], ['a', new El('b', [], ['c'])]))->text(), 'ac');
});

// ------------------------------------------------------------- Style ---

ok('style/mm', abs(Style::length('25.4mm') - 96) < 1e-9);
ok('style/cm', abs(Style::length('2.54cm') - 96) < 1e-9);
ok('style/in', abs(Style::length('1in') - 96) < 1e-9);
ok('style/pt', abs(Style::length('72pt') - 96) < 1e-9);
eq('style/px', Style::length('12px'), 12.0);
eq('style/em', Style::length('2em', 10), 20.0);
eq('style/pct', Style::length('50%', 16, 200), 100.0);
eq('style/bare', Style::length('12'), 12.0);
eq('style/bad', Style::length('abc', 16, 0, 'dflt'), 'dflt');
eq('style/null', Style::length(null, 16, 0, 7), 7);
eq('style/num', Style::length(5), 5);
check('style/compute', function () {
    $parent = Style::compute(El::parse('<g fill="red" font-size="10"/>'), Style::root(), null);
    eq('style/compute-own', [$parent['fill'], $parent['font-size']], ['red', 10.0]);
    $kid = Style::compute(El::parse('<rect/>'), $parent, null);
    eq('style/compute-inherit', $kid['fill'], 'red');
    $over = Style::compute(El::parse('<rect fill="blue" style="fill: green"/>'), $parent, null);
    eq('style/compute-style-wins', $over['fill'], 'green');
    $em = Style::compute(El::parse('<t font-size="2em"/>'), $parent, null);
    eq('style/compute-em', $em['font-size'], 20.0);
    $sheet = new StyleSheet();
    $sheet->addCSS('.a{fill:#111}#b{fill:#222}');
    $el = El::parse('<rect class="a" id="b"/>');
    eq('style/specificity', Style::compute($el, Style::root(), $sheet)['fill'], '#222');
});
eq('style/root', [Style::root()['font-size'], Style::root()['font-family']], [16, 'sans-serif']);

// ------------------------------------------------------------ Binder ---

$bindCases = [
    ["{{#if ok}}YES{{else}}NO{{/if}}|{{#if missing}}Y{{else}}N{{/if}}", ['ok' => '0'], 'YES|N'],
    ["{{#if a}}A{{#if b}}B{{else}}b{{/if}}C{{else}}a{{/if}}", ['a' => 1, 'b' => 0], 'AbC'],
    ["{{#each rows}}{{#if show}}{{name}};{{/if}}{{/each}}", ['rows' => [['name' => 'x', 'show' => 1], ['name' => 'y', 'show' => 0]]], 'x;'],
    ["{{v}}", ['v' => '<a href="x">&amp;</a>'], '&lt;a href="x"&gt;&amp;amp;&lt;/a&gt;'],
    ["{{#each m}}{{@index}}={{this}}|{{/each}}", ['m' => ['a' => 1, 'b' => 2]], '0=1|1=2|'],
    ['{{n | number}}|{{v | currency EUR}}|{{d | date}}', ['n' => 1234567.891, 'v' => 1234.5, 'd' => '2026-10-31'], '1,234,567.891|€1,234.50|October 31, 2026'],
    ['{{x|fixed 1}}|{{s|title}}', ['x' => 2.15, 's' => 'hello brave world'], '2.1|Hello Brave World'],
    ['{{{v}}}|{{v}}', ['v' => '<b>'], '<b>|&lt;b&gt;'],
    ['{{missing}}|{{#if z}}Y{{else}}N{{/if}}', ['z' => 0], '|N'],
    ["{{#each rows}}{{this}}{{/each}}", ['rows' => [1, 2]], '12'],
];
foreach ($bindCases as $i => [$tpl, $data, $want]) {
    eq("bind/case-$i", Binder::bind($tpl, $data), $want);
}
check('bind/filter-corpus', function () use ($DIFF) {
    $tpls = json_decode(file_get_contents($DIFF . 'filter_cases.json'), true);
    $exp = preg_split('/\r?\n/', rtrim(file_get_contents($DIFF . 'filter_expected.txt'), "\n"));
    $vals = [0, -0.0, 1234567.891, -9876.54321, 999.9999, -0.0001, 1e21, 123456789012345680, NAN, INF, -INF,
        1234.5, 1234.5, 1234.5678, -0.001, -0.0, NAN, INF,
        2.675, 2.15, 2.5, -2.5,
        'Héllo Wörld', 'hello brave world',
        '2026-10-31', 1698796800000, 0, '2026', '1698796800000', 'foo', '31/10/2026', '10/31/2026'];
    if (count($tpls) !== 32 || count($exp) !== 32) {
        throw new RuntimeException('corpus size changed');
    }
    $bad = 0;
    $first = '';
    foreach ($tpls as $i => $t) {
        $got = Binder::bind($t, ['v' => $vals[$i]]);
        if ($got !== $exp[$i]) {
            $bad++;
            if ($first === '') {
                $first = "$t => " . var_export($got, true) . " (want " . var_export($exp[$i], true) . ')';
            }
        }
    }
    if ($bad) {
        throw new RuntimeException("$bad mismatches, first: $first");
    }
});

check('bind/array-index', function () {
    // JS smoke §3b: array-index paths (signatories[0].name, companyLines[0],
    // billTo.lines[2]) must resolve — a plain split('.') left
    // 'signatories[0]' as one key, which never exists.
    $doc = Folio::fromSVG(
        '<svg xmlns="http://www.w3.org/2000/svg" width="794" height="1123">' .
        '<text x="50" y="100" font-size="24">{{signatories[0].name}}</text>' .
        '<text x="50" y="140" font-size="24">{{signatories[1].role}}</text>' .
        '<text x="50" y="180" font-size="24">{{companyLines[0]}}</text>' .
        '<text x="50" y="220" font-size="24">{{billTo.lines[2]}}</text></svg>',
        [
            'signatories' => [['name' => 'Dr. Helena Okoro', 'role' => 'Principal'], ['name' => 'Prof. Daniel Mbeki', 'role' => 'Head of Mathematics']],
            'companyLines' => ['27 Independence Road', 'Yaoundé, Cameroon'],
            'billTo' => ['lines' => ['Meridian Education Network', 'Attn: Accounts Payable', '8 Boulevard de la Liberté']],
        ],
        ['defaultFonts' => true],
    );
    $svg = $doc->toSVG(0, ['textMode' => 'text']);
    foreach (['Dr. Helena Okoro', 'Head of Mathematics', '27 Independence Road', '8 Boulevard de la Liberté'] as $v) {
        ok("bind/array-index-$v", str_contains($svg, $v), "missing $v");
    }
    eq('bind/array-index-direct', Binder::bind('{{a[1]}} {{o.b[0].c}}', ['a' => [9, 8], 'o' => ['b' => [['c' => 'X']]]]), '8 X');
});

// -------------------------------------------------------------- Font ---

$fontFiles = ['Lora-Regular.ttf', 'Lora-Bold.ttf', 'Poppins-Regular.ttf', 'Poppins-Bold.ttf', 'PlayfairDisplay-Italic.ttf', 'Cinzel-Bold.ttf', 'GreatVibes-Regular.ttf', 'PinyonScript-Regular.ttf'];
$fontExp = json_decode(file_get_contents($DIFF . 'font_expected.json'), true);
foreach ($fontFiles as $name) {
    check("font/$name", function () use ($FONTS, $name, $fontExp) {
        $f = new TTFont(file_get_contents($FONTS . $name));
        $r = [];
        $r['upm'] = $f->unitsPerEm;
        $r['bbox'] = $f->bbox;
        $r['macStyle'] = $f->macStyle;
        $r['locaFormat'] = $f->locaFormat;
        $r['family'] = $f->familyName;
        $r['full'] = $f->fullName;
        $r['ps'] = $f->postscriptName;
        $r['ascent'] = $f->ascent;
        $r['descent'] = $f->descent;
        $r['gap'] = $f->lineGap;
        $r['cap'] = $f->capHeight;
        $r['xh'] = $f->xHeight;
        $r['weight'] = $f->weightClass;
        $r['italicAngle'] = $f->italicAngle;
        $r['uPos'] = $f->underlinePosition;
        $r['uThick'] = $f->underlineThickness;
        $r['isItalic'] = $f->isItalic;
        $r['isBold'] = $f->isBold;
        $r['isCFF'] = $f->isCFF;
        $r['numGlyphs'] = $f->numGlyphs;
        $r['numH'] = $f->numHMetrics;
        $r['gids'] = [];
        foreach ([32, 65, 97, 48, 233, 8364, 0x4E2D, 0x1F600, 160, 8212] as $cp) {
            $r['gids'][$cp] = $f->glyphIndex($cp);
        }
        $r['adv'] = [];
        foreach ([0, 1, 2, 3, 36, 68, 100] as $g) {
            $r['adv'][$g] = [$f->advance($g), $f->lsb($g)];
        }
        $r['kern'] = [];
        foreach ([['A', 'V'], ['T', 'o'], ['f', 'f'], ['W', 'a'], ['L', 'T'], ['y', '.']] as [$a, $b]) {
            $r['kern'][] = $f->kerning($f->glyphIndex(mb_ord($a)), $f->glyphIndex(mb_ord($b)));
        }
        $r['contoursA'] = array_map(
            fn ($c) => array_map(fn ($p) => ['on' => $p[2], 'x' => $p[0], 'y' => $p[1]], $c),
            $f->contours($f->glyphIndex(65))
        );
        $r['pathA'] = $f->glyphPath($f->glyphIndex(65), 100, 10, 50);
        $r['pathQ'] = $f->glyphPath($f->glyphIndex(81), 24, 0, 0);
        $r['subsetLen'] = strlen($f->subset([0, 36, 68]));
        $h = 0x811C9DC5;
        $sub = $f->subset([0, 36, 68, 100, 200]);
        for ($i = 0, $n = strlen($sub); $i < $n; $i++) {
            $h ^= ord($sub[$i]);
            $h = ($h * 0x01000193) & 0xFFFFFFFF;
        }
        $r['subsetHash'] = dechex($h);
        $g = canon($r);
        $w = canon($fontExp[$name]);
        if ($g !== $w) {
            $gk = array_keys($g);
            $wk = array_keys($w);
            $dk = null;
            foreach ($gk as $k) {
                if (($g[$k] ?? null) !== ($w[$k] ?? null)) {
                    $dk = $k;
                    break;
                }
            }
            throw new RuntimeException("field $dk: got " . substr(json_encode($g[$dk] ?? null), 0, 300) . ' want ' . substr(json_encode($w[$dk] ?? null), 0, 300));
        }
    });
}

function testRegistry(string $fontsDir): Registry
{
    $reg = new Registry();
    $reg->add('Lora', $fontsDir . 'Lora-Regular.ttf');
    $reg->add('Lora', $fontsDir . 'Lora-Bold.ttf', ['weight' => 700]);
    $reg->add('Lora', $fontsDir . 'Lora-Italic.ttf', ['style' => 'italic']);
    $reg->add('Poppins', $fontsDir . 'Poppins-Regular.ttf');
    $reg->add('Poppins', $fontsDir . 'Poppins-Bold.ttf', ['weight' => 700]);
    $reg->alias('sans-serif', 'Poppins');
    $reg->alias('serif', 'Lora');

    return $reg;
}

check('registry/resolve', function () use ($FONTS) {
    $reg = testRegistry($FONTS);
    $f = $reg->resolve('Lora', 700);
    eq('registry/weight', [$f->family, $f->weight], ['Lora', 700]);
    eq('registry/fallback', $reg->resolve('Missing, Lora')->family, 'Lora');
    eq('registry/alias', $reg->resolve('sans-serif')->family, 'Poppins');
    eq('registry/alias-weight', [$reg->resolve('serif', 700)->family, $reg->resolve('serif', 700)->weight], ['Lora', 700]);
    eq('registry/style', $reg->resolve('Lora', 400, 'italic')->style, 'italic');
});
throws('registry/empty', function () {
    (new Registry())->resolve('Lora');
}, 'No fonts registered');
eq('registry/normalize-tab', Registry::normalizeCp(9), 32);
eq('registry/normalize-emsp', Registry::normalizeCp(0x2003), 32);
eq('registry/normalize-plain', Registry::normalizeCp(65), 65);
eq('registry/normalize-nbsp', Registry::normalizeCp(160), 160);
eq('registry/family-list', Registry::parseFamilyList('"Playfair Display", serif'), ['Playfair Display', 'serif']);

// ------------------------------------------------------------ Layout ---

check('layout/widths', function () use ($FONTS) {
    $reg = testRegistry($FONTS);
    $layout = new TextLayout($reg, true);
    $stOf = fn ($svg) => Style::compute(El::parse($svg), Style::root(), null);
    eqJson('layout/w-hello', $layout->width('Hello world', $stOf('<text font-family="Lora" font-size="16">x</text>')), '85.84');
    eqJson('layout/w-av', $layout->width('AV fi', $stOf('<text font-family="Poppins" font-size="12" letter-spacing="2">x</text>')), '36.304');
    eqJson('layout/w-empty', $layout->width('', $stOf('<text font-family="Lora" font-size="16">x</text>')), '0');
    eqJson(
        'layout/metrics',
        $layout->metrics($stOf('<text font-family="Poppins" font-size="14">x</text>')),
        '{"asc":14.700000000000001,"desc":4.9,"lh":21,"above":15.4,"below":5.6,"xh":7.672000000000001,"cap":9.772}'
    );
    eq('layout/face-bold', $layout->face($stOf('<text font-family="Lora" font-size="16" font-weight="700">x</text>'), 'test')->weight, 700);
});

check('layout/corpus', function () use ($FONTS, $FIX, $DIFF) {
    $cases = json_decode(file_get_contents($FIX . 'layout_cases.json'), true);
    $exp = json_decode(file_get_contents($DIFF . 'layout_expected.json'), true);
    $reg = testRegistry($FONTS);
    $layout = new TextLayout($reg, true);
    $bad = 0;
    $first = '';
    foreach ($cases as $i => $svg) {
        $el = El::parse($svg);
        $r = $layout->layoutText($el, Style::compute($el, Style::root(), null), null);
        $got = [
            'runs' => array_map(fn ($x) => ['t' => $x['text'], 'x' => $x['x'], 'y' => $x['y'], 'w' => $x['width'], 'ws' => ($x['ws'] ?? 0) ?: 0], $r['runs']),
            'bbox' => $r['bbox'], 'lines' => $r['lines'], 'height' => $r['height'], 'width' => $r['width'], 'top' => $r['top'] ?? null,
        ];
        if (canon($got) !== canon($exp[$i])) {
            $bad++;
            if ($first === '') {
                $first = "case $i: got " . substr(json_encode(canon($got)), 0, 300) . ' want ' . substr(json_encode(canon($exp[$i])), 0, 300);
            }
        }
    }
    if ($bad) {
        throw new RuntimeException("$bad/20 mismatches, first: $first");
    }
});

// ------------------------------------------------------------ Images ---

$pngExpect = [
    'gray1.png' => [0, 1, false], 'gray2.png' => [0, 2, false], 'gray4.png' => [0, 4, false],
    'gray8.png' => [0, 8, false], 'gray8trns.png' => [0, 8, false], 'grayalpha8.png' => [4, 8, true],
    'rgb8.png' => [2, 8, false], 'rgb8trns.png' => [2, 8, false], 'rgb16.png' => [2, 16, false],
    'rgba8.png' => [6, 8, true], 'rgba16.png' => [6, 16, true],
    'pal1.png' => [3, 1, false], 'pal4.png' => [3, 4, false], 'pal8.png' => [3, 8, false], 'pal8trns.png' => [3, 8, true],
];
foreach ($pngExpect as $file => [$ctype, $depth, $smask]) {
    check("images/$file", function () use ($FIX, $file, $ctype, $depth, $smask) {
        $b = file_get_contents($FIX . $file);
        eq("images/$file-sniff", Images::sniff($b), 'png');
        $p = Images::parsePNG($b);
        eq("images/$file-dims", [$p['width'], $p['height'], $p['depth'], $p['ctype']], [4, 3, $depth, $ctype]);
        $c = Images::pngToPDF($p);
        eq("images/$file-pdfdims", [$c['dict']['Width'], $c['dict']['Height']], [4, 3]);
        eq("images/$file-smask", isset($c['smask']), $smask);
        eq("images/$file-mask", isset($c['dict']['Mask']), in_array($file, ['gray8trns.png', 'rgb8trns.png'], true));
        ok("images/$file-data", strlen(Zlib::inflate($c['data'])) > 0);
    });
}
$jpgExpect = [
    'rgb.jpg' => [320, 200, 3, false], 'gray.jpg' => [64, 48, 1, false],
    'cmyk.jpg' => [100, 100, 4, true], 'prog.jpg' => [800, 600, 3, false],
];
foreach ($jpgExpect as $file => [$w, $h, $comps, $adobe]) {
    check("images/$file", function () use ($FIX, $file, $w, $h, $comps, $adobe) {
        $b = file_get_contents($FIX . $file);
        eq("images/$file-sniff", Images::sniff($b), 'jpeg');
        $j = Images::parseJPEG($b);
        eq("images/$file-dims", [$j['width'], $j['height'], $j['comps'], $j['adobe']], [$w, $h, $comps, $adobe]);
    });
}
eq('images/sniff-svg', Images::sniff('<svg xmlns="http://www.w3.org/2000/svg"/>'), 'svg');
eq('images/sniff-bogus', Images::sniff('hello world'), null);
check('images/load', function () use ($FIX) {
    $uri = 'data:image/png;base64,' . base64_encode(file_get_contents($FIX . 'rgb8.png'));
    ok('images/load-data', str_starts_with(Images::loadImageBytes($uri), "\x89PNG"));
    ok('images/load-file', str_starts_with(Images::loadImageBytes($FIX . 'rgb8.png'), "\x89PNG"));
});
throws('images/load-missing', function () {
    Images::loadImageBytes('/nonexistent/folio-test.png');
});

// ---------------------------------------------------------- Geometry ---

eqJson('geometry/path-abs', Geometry::parsePathData('M10 20 L30 40 Z'), '[{"c":"M","x":10,"y":20},{"c":"L","x":30,"y":40},{"c":"Z"}]');
eqJson('geometry/path-rel', Geometry::parsePathData('m10 10 l5 5'), '[{"c":"M","x":10,"y":10},{"c":"L","x":15,"y":15}]');
check('geometry/arc', function () {
    $segs = Geometry::parsePathData('M0 0 A 10 10 0 0 1 20 0');
    ok('geometry/arc-first', $segs[0] === ['c' => 'M', 'x' => 0.0, 'y' => 0.0] || $segs[0] === ['c' => 'M', 'x' => 0, 'y' => 0]);
    $cs = array_filter($segs, fn ($s) => $s['c'] === 'C');
    ok('geometry/arc-curves', count($cs) > 0);
    ok('geometry/arc-only-mc', count(array_filter($segs, fn ($s) => $s['c'] !== 'M' && $s['c'] !== 'C')) === 0);
});
check('geometry/rect', function () {
    $s = Geometry::rectSegs(0, 0, 10, 10);
    eqJson('geometry/rect-box', Geometry::segsBox($s), '[0,0,10,10]');
    ok('geometry/rect-lines', count(array_filter($s, fn ($x) => $x['c'] === 'C')) === 0);
    $r = Geometry::rectSegs(0, 0, 10, 10, 2, 2);
    ok('geometry/rect-round', count(array_filter($r, fn ($x) => $x['c'] === 'C')) === 4);
    eqJson('geometry/rect-round-box', Geometry::segsBox($r), '[0,0,10,10]');
});
check('geometry/ellipse', function () {
    $s = Geometry::ellipseSegs(0, 0, 10, 5);
    eq('geometry/ellipse-count', count($s), 6);
    eq('geometry/ellipse-first', $s[0]['c'], 'M');
    eqJson('geometry/ellipse-box', Geometry::segsBox($s), '[-10,-5,10,5]');
});
eqJson('geometry/poly', Geometry::polySegs('0,0 10,0 10,10', true), '[{"c":"M","x":0,"y":0},{"c":"L","x":10,"y":0},{"c":"L","x":10,"y":10},{"c":"Z"}]');
eq('geometry/poly-empty', Geometry::polySegs('', false), []);
eqJson('geometry/transform', Geometry::transformSegs([['c' => 'M', 'x' => 1, 'y' => 2]], Matrix::translate(10, 20)), '[{"c":"M","x":11,"y":22}]');
eqJson('geometry/box', Geometry::segsBox([['c' => 'M', 'x' => 1, 'y' => 5], ['c' => 'L', 'x' => -2, 'y' => 3]]), '[-2,3,1,5]');

// --------------------------------------------------------------- Pdf ---

eq('pdf/num-int', PdfFormat::num(1), '1');
eq('pdf/num-float', PdfFormat::num(1.5), '1.5');
eq('pdf/num-fuzz', PdfFormat::num(0.1 + 0.2), '0.3');
eq('pdf/num-negzero', PdfFormat::num(-0.0), '0');
eq('pdf/num-100', PdfFormat::num(100.0), '100');
eq('pdf/num-huge', PdfFormat::num(1e21), '1e+21');
eq('pdf/ser-scalars', [PdfFormat::serialize(null), PdfFormat::serialize(true), PdfFormat::serialize(7), PdfFormat::serialize('/Name')], ['null', 'true', '7', '/Name']);
eq('pdf/ser-ref', PdfFormat::serialize(new Ref(3)), '3 0 R');
eq('pdf/ser-raw', PdfFormat::serialize(new Raw('(x)')), '(x)');
eq('pdf/ser-string', PdfFormat::serialize(new PdfString('A')), '<FEFF0041>');
eq('pdf/ser-string-uni', PdfFormat::serialize(new PdfString('é')), '<FEFF00e9>');
eq('pdf/ser-array', PdfFormat::serialize([1, new Ref(2)]), '[1 2 0 R]');
eq('pdf/ser-dict', PdfFormat::serialize(['A' => 1, 'B' => null, 'C' => new Ref(4)]), '<</A 1 /C 4 0 R>>');
check('pdf/doc', function () {
    $pdf = new PdfDoc();
    $r1 = $pdf->alloc();
    eq('pdf/alloc', $r1->n, 1);
    $pdf->set($r1, ['Type' => '/Catalog']);
    $r2 = $pdf->add(['N' => 5]);
    eq('pdf/add', $r2->n, 2);
    $info = $pdf->add(['Producer' => new PdfString('T')]);
    $out = $pdf->build($r1, $info, 'ab12');
    ok('pdf/header', str_starts_with($out, "%PDF-1.7\n"));
    ok('pdf/xref', PdfCheck::xrefValid($out));
    ok('pdf/size', str_contains($out, '/Size 4'));
    ok('pdf/id', str_contains($out, '/ID [<ab12> <ab12>]'));
});
check('pdf/streams', function () {
    $pdf = new PdfDoc();
    $root = $pdf->add(['Type' => '/Catalog']);
    $pdf->add(new PdfStream([], 'xy'));
    $pdf->add(new PdfStream([], str_repeat('a', 1000)));
    $info = $pdf->add([]);
    $out = $pdf->build($root, $info, 'id');
    ok('pdf/small-raw', str_contains($out, "stream\nxy\nendstream"));
    $n = substr_count($out, '/FlateDecode');
    eq('pdf/big-flate', $n, 1);
    $objs = PdfCheck::objects($out);
    foreach ($objs as $o) {
        if ($o['stream'] !== null && str_contains($o['dict'], '/FlateDecode')) {
            eq('pdf/inflate', PdfCheck::inflate($o['stream'], $o['dict']), str_repeat('a', 1000));
        }
    }
});

// ------------------------------------------------------------ Builder ---

eq('builder/attrs', Canvas::attrs(['color' => 'red', 'size' => 12, 'bold' => true, 'italic' => false, 'fontFamily' => 'Lora', 'lineWidth' => 2, 'dash' => [6, 3], 'radius' => 5, 'custom' => null, 'x' => false, 'align' => 'center', 'underline' => true, 'strike' => 0]), ['fill' => 'red', 'font-size' => '12', 'font-weight' => '700', 'font-family' => 'Lora', 'stroke-width' => '2', 'stroke-dasharray' => '6 3', 'rx' => '5', 'text-align' => 'center', 'text-decoration' => 'underline']);
eq('builder/attrs-camel', Canvas::attrs(['strokeLinecap' => 'round']), ['stroke-linecap' => 'round']);
eq('builder/attrs-skip', Canvas::attrs(['a' => 1, 'b' => 2], ['b']), ['a' => '1']);

function testDoc(): Folio
{
    return new Folio(['defaultFonts' => true]);
}

check('builder/shapes', function () {
    $p = testDoc()->addPage();
    $r = $p->rect(1, 2, 3, 4, ['fill' => 'red']);
    eq('builder/rect', $r->attrs, ['x' => '1', 'y' => '2', 'width' => '3', 'height' => '4', 'fill' => 'red']);
    eq('builder/line-def', $p->line(0, 0, 1, 1)->attrs['stroke'], '#000');
    eq('builder/line-over', $p->line(0, 0, 1, 1, ['stroke' => 'red'])->attrs['stroke'], 'red');
    eq('builder/polyline', $p->polyline([[0, 0], [1, 1]])->attrs['points'], '0 0 1 1');
    eq('builder/text-anchor', $p->text('t', 0, 0, ['align' => 'center'])->attrs['text-anchor'], 'middle');
    eq('builder/text-anchor-bad', $p->text('t', 0, 0, ['align' => 'justify'])->attrs['text-anchor'], 'start');
    eq('builder/baseline', $p->text('t', 0, 0, ['baseline' => 'middle'])->attrs['dominant-baseline'], 'central');
    eq('builder/baseline-raw', $p->text('t', 0, 0, ['baseline' => 'foo'])->attrs['dominant-baseline'], 'foo');
    // Gradient ids are scoped to the document (lg{docId}-{n}, mirroring the
    // JS engine's _uid): two documents never share an id, so two SVGs
    // embedded in one page cannot collide.
    $g1 = $p->linearGradient(['red', 'blue']);
    ok('builder/grad-uid', (bool) preg_match('/^url\(#lg\d+-\d+\)$/', $g1), $g1);
    $g2 = $p->radialGradient(['red', 'blue']);
    ok('builder/rgrad-uid', (bool) preg_match('/^url\(#rg\d+-\d+\)$/', $g2), $g2);
    $other = testDoc()->addPage()->linearGradient(['red', 'blue']);
    ok('builder/grad-uid-unique', $other !== $g1, "$other vs $g1");
});
throws('builder/textblock-width', function () {
    testDoc()->addPage()->textBlock('x', ['x' => 0, 'y' => 0, 'width' => 0]);
}, 'positive width');
check('builder/textblock-table', function () {
    $p = testDoc()->addPage();
    $tb = $p->textBlock("Hello\nwrapped world AV", ['x' => 50, 'y' => 700, 'width' => 120, 'size' => 14]);
    eqJson('builder/textblock', ['x' => $tb['x'], 'y' => $tb['y'], 'width' => $tb['width'], 'height' => $tb['height'], 'bottom' => $tb['bottom'], 'lines' => $tb['lines']], '{"x":50,"y":700,"width":120,"height":56.7,"bottom":756.7,"lines":3}');
    eqJson('builder/measure', $p->measureText('Measure AV', ['width' => 200, 'size' => 12]), '{"width":71.148,"height":16.200000000000003,"lines":1}');
    $tbl = $p->table([
        'x' => 50, 'y' => 800, 'width' => 300,
        'columns' => [['key' => 'a', 'title' => 'A', 'width' => '2*'], ['key' => 'b', 'title' => 'B', 'width' => 60]],
        'rows' => [['a' => 'one', 'b' => '1'], ['a' => 'two wraps here a bit', 'b' => '2']],
    ]);
    eqJson('builder/table', ['y' => $tbl['y'], 'bottom' => $tbl['bottom'], 'height' => $tbl['height']], '{"y":880.5500000000001,"bottom":880.5500000000001,"height":80.55000000000007}');
});
check('builder/textblock-align', function () {
    // Text alignment in textBlock: left / center / right / justify — mirrors
    // the JS engine smoke test section 7. The engine must align the text
    // WITHIN its box: center/right offset the lines, justify stretches the
    // non-last lines to the wrap width by distributing extra word spacing
    // (the last line stays left). This is the behaviour the Designer's
    // text-alignment control relies on.
    $text = 'The quick brown fox jumps over the lazy dog and runs away into the forest to hide from the hunters.';
    $tspans = function (string $svg): array {
        preg_match_all('/<tspan([^>]*)>([^<]*)<\/tspan>/', $svg, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $mm) {
            $a = $mm[1];
            $ws = preg_match('/word-spacing="([^"]+)"/', $a, $w) ? (float) $w[1] : null;
            preg_match('/x="([^"]+)"/', $a, $x);
            preg_match('/y="([^"]+)"/', $a, $y);
            $out[] = ['x' => (float) $x[1], 'y' => (float) $y[1], 'ws' => $ws, 'text' => $mm[2]];
        }
        return $out;
    };
    $render = function (string $align) use ($text, $tspans): array {
        $doc = testDoc();
        $doc->addPage()->textBlock($text, ['x' => 50, 'y' => 100, 'width' => 300, 'size' => 16, 'font' => 'Poppins', 'align' => $align]);
        return $tspans($doc->toSVG(0, ['textMode' => 'text']));
    };
    $byLine = function (array $ts): array {
        $lines = [];
        foreach ($ts as $t) {
            $lines[sprintf('%.3f', $t['y'])][] = $t;
        }
        return array_values($lines);
    };
    $eps = 0.01;
    // left: every line starts at the block x, no word spacing
    $left = $render('left');
    ok('builder/align-left-lines', count($left) >= 2, 'aligned text should wrap to several lines');
    $allX = true;
    $noWs = true;
    foreach ($left as $t) {
        if (abs($t['x'] - 50) >= $eps) {
            $allX = false;
        }
        if ($t['ws'] !== null) {
            $noWs = false;
        }
    }
    ok('builder/align-left-x', $allX, 'left-aligned lines should all start at the block x');
    ok('builder/align-left-ws', $noWs, 'left-aligned lines should have no word spacing');
    // center / right: lines are offset to the right of the block x, and a
    // centred line starts left of the same right-aligned line
    $center = $render('center');
    $right = $render('right');
    $cOff = true;
    $rOff = true;
    foreach ($center as $t) {
        if ($t['x'] <= 50) {
            $cOff = false;
        }
    }
    foreach ($right as $t) {
        if ($t['x'] <= 50) {
            $rOff = false;
        }
    }
    ok('builder/align-center-off', $cOff, 'center-aligned lines should be offset right of the block x');
    ok('builder/align-right-off', $rOff, 'right-aligned lines should be offset right of the block x');
    $cLines = $byLine($center);
    $rLines = $byLine($right);
    ok('builder/align-center-right-lines', count($cLines) === count($rLines), 'center and right should wrap to the same lines');
    $cLeft = true;
    foreach ($cLines as $i => $line) {
        if ($line[0]['x'] >= $rLines[$i][0]['x']) {
            $cLeft = false;
        }
    }
    ok('builder/align-center-left-of-right', $cLeft, 'a centred line should start left of the same right-aligned line');
    // single-line exact positions (measureText gives the exact text width)
    $doc2 = testDoc();
    $mw = $doc2->addPage()->measureText('Alignment check', ['size' => 16, 'font' => 'Poppins'])['width'];
    $single = function (string $align) use ($tspans): float {
        $d = testDoc();
        $d->addPage()->textBlock('Alignment check', ['x' => 50, 'y' => 100, 'width' => 400, 'size' => 16, 'font' => 'Poppins', 'align' => $align]);
        return $tspans($d->toSVG(0, ['textMode' => 'text']))[0]['x'];
    };
    ok('builder/align-single-left', abs($single('left') - 50) < $eps, 'single-line left should start at the block x');
    ok('builder/align-single-center', abs($single('center') - (50 + (400 - $mw) / 2)) < $eps, 'single-line center should be centred in the block');
    ok('builder/align-single-right', abs($single('right') - (50 + 400 - $mw)) < $eps, 'single-line right should end at the block edge');
    // justify: non-last lines carry distributed word spacing; the last line does not
    $just = $render('justify');
    $jLines = $byLine($just);
    ok('builder/align-justify-lines', count($jLines) >= 2, 'justified text should wrap to several lines');
    $stretched = true;
    for ($i = 0; $i < count($jLines) - 1; $i++) {
        $has = false;
        foreach ($jLines[$i] as $t) {
            if ($t['ws'] !== null && $t['ws'] > 0) {
                $has = true;
            }
        }
        if (!$has) {
            $stretched = false;
        }
    }
    ok('builder/align-justify-stretch', $stretched, 'justified non-last lines should carry distributed word spacing');
    $lastNoWs = true;
    foreach ($jLines[count($jLines) - 1] as $t) {
        if ($t['ws'] !== null) {
            $lastNoWs = false;
        }
    }
    ok('builder/align-justify-last', $lastNoWs, 'the last justified line should not be stretched');
    $justX = true;
    foreach ($just as $t) {
        if (abs($t['x'] - 50) >= $eps) {
            $justX = false;
        }
    }
    ok('builder/align-justify-x', $justX, 'justified lines should all start at the block x');
});
check('builder/page', function () {
    $doc = new Folio(['margin' => 10]);
    $p = $doc->addPage();
    $box = $p->box();
    eq('builder/box', [$box['x'], $box['y']], [10, 10]);
    ok('builder/box-w', abs($box['width'] - ($p->width - 20)) < 1e-9);
    $p->background('#fff');
    $p->layer('overlay');
    $layers = array_map(fn ($c) => $c->attrs['data-layer'] ?? '?', array_filter($p->tree()->children, fn ($c) => $c instanceof El && isset($c->attrs['data-layer'])));
    eq('builder/layer-order', array_values($layers), ['background', 'main', 'overlay']);
    eq('builder/bg-order', $p->getLayer('background')->order, -1000);
    // uid() is per-document (x{docId}-{n}): two documents get different
    // ids, one document gets an incrementing counter.
    $d1 = testDoc();
    $d2 = testDoc();
    ok('builder/uid-unique', $d1->uid('x') !== $d2->uid('x'));
    $u1 = $d1->uid('x');
    $u2 = $d1->uid('x');
    ok('builder/uid-counter', (bool) preg_match('/^x\d+-(\d+)$/', $u1, $m1) && (bool) preg_match('/^x\d+-(\d+)$/', $u2, $m2) && (int) $m2[1] === (int) $m1[1] + 1, "$u1 vs $u2");
});

// -------------------------------------------------------------- Folio ---

eq('folio/sizes-a4', Folio::sizes()['A4'], [793.7007874015749, 1122.5196850393702]);
eq('folio/inch', Folio::inch(2), 192.0);
eq('folio/pt', Folio::pt(72), 96.0);
ok('folio/mm', abs(Folio::mm(25.4) - 96) < 1e-9);
eq('folio/normMargin-num', Folio::normMargin(48), ['top' => 48, 'right' => 48, 'bottom' => 48, 'left' => 48]);
eq('folio/normMargin-2', Folio::normMargin([1, 2]), ['top' => 1, 'right' => 2, 'bottom' => 1, 'left' => 2]);
eq('folio/normMargin-4', Folio::normMargin([1, 2, 3, 4]), ['top' => 1, 'right' => 2, 'bottom' => 3, 'left' => 4]);
eq('folio/normMargin-obj', Folio::normMargin(['top' => 5]), ['top' => 5, 'right' => 0, 'bottom' => 0, 'left' => 0]);
check('folio/addPage', function () {
    $d = new Folio();
    $p = $d->addPage();
    ok('folio/a4-portrait', $p->width < $p->height);
    $l = $d->addPage(['orientation' => 'landscape']);
    ok('folio/landscape', $l->width > $l->height);
    $c = $d->addPage(['size' => [100, 50]]);
    eq('folio/custom-size', [$c->width, $c->height], [100.0, 50.0]);
    $o = $d->addPage(['size' => ['width' => 90, 'height' => 80]]);
    eq('folio/obj-size', [$o->width, $o->height], [90.0, 80.0]);
});
throws('folio/bad-size', function () {
    (new Folio())->addPage(['size' => 'A9']);
}, 'Unknown page size');
check('folio/svg-page', function () {
    $d = Folio::fromSVG('<svg width="200" height="100"><text x="5" y="10">{{t}}</text></svg>', ['t' => 'Bound!'], ['defaultFonts' => true]);
    eq('folio/svg-size', [$d->page(0)->width, $d->page(0)->height], [200.0, 100.0]);
    ok('folio/svg-bound', str_contains($d->toSVG(), 'Bound!'));
    eq('folio/svg-xmlns', $d->page(0)->root->attrs['xmlns'], 'http://www.w3.org/2000/svg');
});
throws('folio/svg-root', function () {
    (new Folio())->addSVGPage('<g></g>');
}, 'Root element must be');
check('folio/pages', function () {
    $d = new Folio();
    $d->addPage();
    $d->addPage();
    eq('folio/page', $d->page(1) instanceof Page, true);
    eq('folio/page-miss', $d->page(9), null);
    $n = 0;
    $d->eachPage(function ($p, $i, $total) use (&$n) {
        $n++;
        if ($total !== 2) {
            throw new RuntimeException('bad total');
        }
    });
    eq('folio/each', $n, 2);
    eq('folio/measure', (new Folio(['defaultFonts' => true]))->measureText('hi', ['width' => 100])['lines'], 1);
});

function buildMini(): Folio
{
    $doc = new Folio(['defaultFonts' => true, 'title' => 'Mini Tést']);
    $p = $doc->addPage();
    $p->textBlock("Hello\nwrapped world AV", ['x' => 50, 'y' => 700, 'width' => 120, 'size' => 14]);
    $p->measureText('Measure AV', ['width' => 200, 'size' => 12]);
    $p->table([
        'x' => 50, 'y' => 800, 'width' => 300,
        'columns' => [['key' => 'a', 'title' => 'A', 'width' => '2*'], ['key' => 'b', 'title' => 'B', 'width' => 60]],
        'rows' => [['a' => 'one', 'b' => '1'], ['a' => 'two wraps here a bit', 'b' => '2']],
    ]);
    $p->rect(50, 50, 200, 100, ['fill' => '#ff0000', 'stroke' => '#000', 'lineWidth' => 2]);
    $p->circle(400, 100, 40, ['fill' => '#0000ff']);
    $p->text('Mini AV 123', 50, 250, ['size' => 24, 'font' => 'Poppins', 'bold' => true]);

    return $doc;
}

check('folio/pdf', function () {
    $doc = buildMini();
    $pdf = $doc->toPDF(['date' => new DateTimeImmutable('2026-01-01T00:00:00Z'), 'id' => 'mini']);
    ok('folio/pdf-header', str_starts_with($pdf, "%PDF-1.7\n"));
    ok('folio/pdf-xref', PdfCheck::xrefValid($pdf));
    eq('folio/pdf-pages', PdfCheck::pageCount($pdf), 1);
    eq('folio/pdf-title', PdfCheck::infoTitle($pdf), 'Mini Tést');
    ok('folio/pdf-date', str_contains($pdf, '(D:20260101000000Z)'));
    eq('folio/pdf-deterministic', $doc->toPDF(['date' => new DateTimeImmutable('2026-01-01T00:00:00Z'), 'id' => 'mini']), $pdf);
    $other = $doc->toPDF(['date' => new DateTimeImmutable('2026-01-01T00:00:00Z'), 'id' => 'other']);
    eq('folio/pdf-id-only', PdfCheck::normalize($other), PdfCheck::normalize($pdf));
    $found = ['rg' => false, 'TJ' => false, 're' => false];
    foreach (PdfCheck::objects($pdf) as $o) {
        $s = PdfCheck::inflate($o['stream'], $o['dict']) ?? '';
        foreach (array_keys($found) as $k) {
            if (str_contains($s, $k)) {
                $found[$k] = true;
            }
        }
    }
    eq('folio/pdf-ops', $found, ['rg' => true, 'TJ' => true, 're' => true]);
});
throws('folio/pdf-empty', function () {
    (new Folio())->toPDF();
}, 'no pages');
check('folio/svg', function () {
    $doc = buildMini();
    $svg = $doc->toSVG();
    ok('folio/svg-header', str_starts_with($svg, '<?xml version="1.0" encoding="UTF-8"?>'));
    ok('folio/svg-path', str_contains($svg, '<path') && str_contains($svg, 'aria-label'));
    $live = $doc->toSVG(0, ['textMode' => 'text']);
    ok('folio/svg-live', str_contains($live, '@font-face') && str_contains($live, '<tspan'));
    $noembed = $doc->toSVG(0, ['textMode' => 'text', 'embedFonts' => false]);
    ok('folio/svg-noembed', !str_contains($noembed, '@font-face') && str_contains($noembed, '<tspan'));
    eq('folio/svgs', count($doc->toSVGs()), 1);
});
throws('folio/svg-missing', function () {
    buildMini()->toSVG(4);
}, 'No page 4');
check('folio/save', function () {
    $tmp = sys_get_temp_dir() . '/folio_test_' . getmypid();
    @mkdir($tmp);
    $doc = buildMini();
    $pdf = $doc->savePDF($tmp . '/a.pdf');
    ok('folio/save-pdf', is_file($pdf) && filesize($pdf) > 1000);
    $svgs = $doc->saveSVG($tmp . '/a.svg');
    eq('folio/save-svg-single', $svgs, [$tmp . '/a.svg']);
    $doc->addPage();
    $multi = $doc->saveSVG($tmp . '/m.svg');
    eq('folio/save-svg-multi', $multi, [$tmp . '/m-1.svg', $tmp . '/m-2.svg']);
    array_map('unlink', glob($tmp . '/*'));
    rmdir($tmp);
});

// ---------------------------------------------------------- Templates ---

$templatePages = ['certificate' => 1, 'letter' => 1, 'report-card' => 1, 'transcript' => 2, 'invoice' => 1, 'id-card' => 2];
foreach ($templatePages as $name => $pages) {
    check("templates/$name", function () use ($name, $pages) {
        $doc = Folio::fromTemplate($name);
        eq("templates/$name-pages", count($doc->pages), $pages);
        $pdf = $doc->toPDF(['date' => new DateTimeImmutable('2026-01-01T00:00:00Z'), 'id' => 't']);
        eq("templates/$name-pdf-pages", PdfCheck::pageCount($pdf), $pages);
        ok("templates/$name-xref", PdfCheck::xrefValid($pdf));
    });
}
check('templates/meta', function () {
    $list = Folio::templates();
    eq('templates/count', count($list), 6);
    eq('templates/title', Folio::template('invoice')['title'], 'Invoice');
    ok('templates/sample', isset(Folio::template('invoice')['sample']['items']));
    $over = Folio::fromTemplate('letter', ['org' => 'OVERRIDE'], ['title' => 'Custom Title']);
    eq('templates/override', PdfCheck::infoTitle($over->toPDF(['id' => 'x'])), 'Custom Title');
    ok('templates/data-override', str_contains($over->toSVG(), 'OVERRIDE'));
});
throws('templates/unknown', function () {
    Folio::fromTemplate('nope');
}, 'Unknown template');
check('templates/register', function () {
    $orig = Folio::template('invoice');
    Folio::registerTemplate('invoice', ['title' => 'X', 'render' => function () {}]);
    eq('templates/override-reg', Folio::template('invoice')['title'], 'X');
    Folio::registerTemplate('invoice', $orig);
    eq('templates/restored', Folio::template('invoice')['title'], 'Invoice');
});
// Image assets: a logo given as an embedded data: URI renders an <image> in
// the SVG, and so does a logo given as an external URL (fetched and embedded
// by Canvas::image). A logo that cannot be loaded — an unreachable remote
// URL offline, a missing file — is SKIPPED, not failed (Kit::safeImage
// guards every template image call): the document still renders, without
// that asset. Verified by running Folio::fromTemplate('report-card',
// ['logo' => 'https://127.0.0.1:9/nope.png']) offline: before the guard it
// threw "Cannot fetch remote image"; with the guard it renders.
check('templates/image-assets', function () use ($FIX) {
    $uri = 'data:image/png;base64,' . base64_encode(file_get_contents($FIX . 'rgb8.png'));
    $svg = Folio::fromTemplate('report-card', ['logo' => $uri])->toSVG();
    ok('templates/image-assets-data-uri', str_contains($svg, '<image') && str_contains($svg, 'href="data:image/png;base64,'));
    $url = 'https://raw.githubusercontent.com/andojoks/folio-studio-php/main/tests/fixtures/rgb8.png';
    try {
        $svg2 = Folio::fromTemplate('report-card', ['logo' => $url])->toSVG();
        ok('templates/image-assets-url', str_contains($svg2, '<image') && str_contains($svg2, 'href="data:image/png;base64,'));
    } catch (Throwable) {
        // skipped without network
    }
    try {
        $b = Images::loadImageBytes($url);
        ok('templates/image-assets-url-bytes', str_starts_with($b, "\x89PNG"));
    } catch (Throwable) {
        // skipped without network
    }
    // Deterministic skip (no network involved): a missing local file renders
    // the document without the logo. The same guard covers an unreachable
    // remote URL (verified manually offline with the proxy cleared:
    // https://127.0.0.1:9/nope.png renders without <image>); it is not
    // asserted here because a remote fetch through the sandbox egress proxy
    // can stall the suite for the socket timeout.
    $noFile = Folio::fromTemplate('report-card', ['logo' => '/nonexistent/folio-test-logo.png'])->toSVG();
    ok('templates/image-assets-skip-missing', !str_contains($noFile, '<image'));
});
// Custom themes: a theme object passed as ['theme' => [...]] merges over the
// named preset (Kit::theme), so the builder can define its own themes.
check('templates/custom-theme', function () {
    $svg = Folio::fromTemplate('invoice', [], ['theme' => ['accent' => '#123456']])->toSVG();
    ok('templates/custom-theme-merge', str_contains($svg, '#123456'));
});

// ------------------------------------------------------------ Goldens ---

check('golden/mini-pdf', function () use ($FIX) {
    $pdf = buildMini()->toPDF(['date' => new DateTimeImmutable('2026-01-01T00:00:00Z'), 'id' => 'mini']);
    eq('golden/mini-pdf', PdfCheck::normalize($pdf), file_get_contents($FIX . 'golden_mini.pdfn'));
});
check('golden/mini-svg', function () use ($FIX) {
    eq('golden/mini-svg', buildMini()->toSVG(0, []), file_get_contents($FIX . 'golden_mini.svg'));
});
check('golden/invoice-pdf', function () use ($FIX) {
    $pdf = Folio::fromTemplate('invoice', [], [])->toPDF(['date' => new DateTimeImmutable('2026-01-01T00:00:00Z'), 'id' => 'inv']);
    eq('golden/invoice-pdf', PdfCheck::normalize($pdf), file_get_contents($FIX . 'golden_invoice.pdfn'));
});

// ---------------------------------------------------------------- Spec ---

eq('spec/solid', Spec::solid('#fff'), ['type' => 'solid', 'color' => '#fff']);
check('spec/constructors', function () {
    $e = Spec::newElement('rect');
    eq('spec/el-keys', [$e['type'], $e['name'], $e['x'], $e['w']], ['rect', 'Rectangle', 80, 220]);
    ok('spec/el-id', is_string($e['id']) && $e['id'] !== '');
    $t = Spec::newElement('text', ['x' => 1]);
    eq('spec/el-over', [$t['x'], $t['text']['font']], [1, 'Poppins']);
    eq('spec/page', Spec::newPage()['background'], ['type' => 'solid', 'color' => '#ffffff']);
    $p = Spec::newProject();
    eq('spec/project', [$p['width'], $p['height'], count($p['pages'])], [793.7, 1122.5, 1]);
    ok('spec/clone', Spec::clone(['a' => [1]]) == ['a' => [1]]);
});
eq('spec/getPath', Spec::getPath(['a' => ['b' => [10, 20]]], 'a.b[1]'), 20);
eq('spec/getPath-miss', Spec::getPath(['a' => 1], 'a.b.c'), null);
eq('spec/bindText', Spec::bindText('Hi {{name | upper}}!', ['name' => 'ada']), 'Hi ADA!');
eq('spec/bindText-miss', Spec::bindText('[{{a.b}}]', []), '[]');
eq('spec/bindText-nofilter', Spec::bindText('{{v|nosuch}}', ['v' => 'x']), 'x');
eqJson('spec/poly-first', Spec::polyPoints(0, 0, 10, 10, 5, 0.5)[0], '[5,0]');
eq('spec/poly-count', count(Spec::polyPoints(0, 0, 10, 10, 5, 0.5)), 10);
eq('spec/poly-plain', count(Spec::polyPoints(0, 0, 10, 10, 6, 1)), 6);
eq('spec/dash', Spec::dashArr('6 3,x'), [6.0, 3.0]);
eq('spec/dash-empty', Spec::dashArr(''), []);
check('spec/paint', function () {
    $p = testDoc()->addPage();
    eq('spec/paint-null', Spec::paintOf($p, null), 'none');
    eq('spec/paint-solid', Spec::paintOf($p, ['type' => 'solid', 'color' => '#abc']), '#abc');
    $grad = Spec::paintOf($p, ['type' => 'linear', 'angle' => 90, 'stops' => [['o' => 0, 'c' => '#000'], ['o' => 1, 'c' => '#fff']]]);
    ok('spec/paint-grad', (bool) preg_match('/^url\(#lg\d+-\d+\)$/', $grad), $grad);
});

function specProject(): array
{
    $rect = fn ($id, $over) => array_merge(Spec::newElement('rect'), ['id' => $id], $over);

    return [
        'name' => 'T', 'width' => 400, 'height' => 300,
        'pages' => [[
            'id' => 'p1', 'background' => ['type' => 'solid', 'color' => '#ffffff'],
            'elements' => [
                $rect('e1', ['x' => 10, 'y' => 10, 'w' => 100, 'h' => 50, 'fill' => ['type' => 'solid', 'color' => '#ff0000']]),
                array_merge(Spec::newElement('text'), ['id' => 'e2', 'x' => 10, 'y' => 70, 'w' => 200,
                    'text' => ['content' => 'Hi {{name}}!', 'font' => 'Poppins', 'size' => 16, 'weight' => 400, 'italic' => false, 'align' => 'left', 'lineHeight' => 1.3, 'letterSpacing' => 0, 'transform' => 'none', 'underline' => false, 'valign' => 'top']]),
                $rect('e3', ['hidden' => true]),
                array_merge(Spec::newElement('table'), ['id' => 'e4', 'x' => 10, 'y' => 120, 'w' => 300,
                    'columns' => [['key' => 'a', 'title' => 'A', 'width' => '1*', 'align' => 'left']],
                    'rows' => [], 'rowsKey' => 'rows']),
            ],
        ]],
    ];
}

check('spec/buildDoc', function () {
    $r = Spec::buildDoc(specProject(), ['name' => 'Ada', 'rows' => [['a' => 'r1'], ['a' => 'r2']]], ['defaultFonts' => true]);
    eq('spec/measured-keys', array_keys($r['measured']), ['e1', 'e2', 'e4']);
    eq('spec/measured-rect', $r['measured']['e1'], ['w' => 100, 'h' => 50]);
    $tree = $r['doc']->page(0)->tree();
    $ser = El::serialize($tree);
    ok('spec/bound-text', str_contains($ser, 'Hi Ada!'));
    ok('spec/bound-rows', str_contains($ser, 'r1') && str_contains($ser, 'r2'));
    $pdf = $r['doc']->toPDF(['id' => 's']);
    eq('spec/pdf-pages', PdfCheck::pageCount($pdf), 1);
    ok('spec/pdf-xref', PdfCheck::xrefValid($pdf));
    $raw = Spec::buildDoc(specProject(), ['name' => 'Ada', 'rows' => []], ['defaultFonts' => true, 'raw' => true]);
    ok('spec/raw', str_contains(El::serialize($raw['doc']->page(0)->tree()), 'Hi {{name}}!'));
});
check('spec/rotate', function () {
    $r = Spec::buildDoc([
        'name' => 'R', 'width' => 200, 'height' => 200,
        'pages' => [['id' => 'p', 'elements' => [
            array_merge(Spec::newElement('rect'), ['id' => 'e', 'x' => 10, 'y' => 10, 'w' => 100, 'h' => 50, 'rotate' => 30, 'opacity' => 0.5]),
        ]]],
    ], [], ['defaultFonts' => true]);
    $ser = El::serialize($r['doc']->page(0)->tree());
    ok('spec/rotate-attr', str_contains($ser, 'transform="rotate(30 '));
    ok('spec/rotate-opacity', str_contains($ser, 'opacity="0.5"'));
});

// ------------------------------------------- Spec: path / pattern / radial (P1-43) ---

check('spec/constructors-path', function () {
    $e = Spec::newElement('path');
    eq('spec/path-defaults', [$e['type'], $e['name'], $e['w'], $e['h'], $e['d'], $e['ow'], $e['oh']], ['path', 'Path', 120, 120, '', 120, 120]);
    $t = Spec::newElement('text', ['text' => ['content' => 'Hi']]);
    eq('spec/text-deepmerge', [$t['text']['content'], $t['text']['font'], $t['text']['size']], ['Hi', 'Poppins', 26]);
    eq('spec/project-assets', Spec::newProject()['assets'], []);
});

check('spec/differential', function () {
    // Round-trip a project containing the four cases the PHP Spec used to
    // drop or misrender vs js/model.js: a path element, a points polygon,
    // a pattern paint and a radial gradient with cx/cy/r. The JS behaviour
    // (read from folio-studio-builder/js/model.js) is: path/polygon-points
    // are drawn inside a group mapping the stored bbox (ow/oh) onto x/y/w/h;
    // pattern paints replay their tile items via c.pattern(); radial
    // gradients pass cx/cy/r through.
    $proj = [
        'name' => 'Diff', 'width' => 400, 'height' => 300,
        'pages' => [[
            'id' => 'p1', 'background' => ['type' => 'solid', 'color' => '#ffffff'],
            'elements' => [
                array_merge(Spec::newElement('path'), ['id' => 'e-path', 'x' => 10, 'y' => 10, 'w' => 60, 'h' => 60, 'ow' => 120, 'oh' => 120, 'd' => 'M0 0 L120 120 L0 120 Z']),
                array_merge(Spec::newElement('polygon'), ['id' => 'e-poly', 'x' => 100, 'y' => 10, 'w' => 80, 'h' => 40, 'ow' => 80, 'oh' => 40, 'points' => [[0, 0], [80, 0], [40, 40]]]),
                array_merge(Spec::newElement('rect'), ['id' => 'e-pat', 'x' => 10, 'y' => 100, 'w' => 100, 'h' => 50,
                    'fill' => ['type' => 'pattern', 'w' => 10, 'h' => 10, 'items' => [
                        ['tag' => 'rect', 'attrs' => ['x' => 0, 'y' => 0, 'width' => 5, 'height' => 5, 'fill' => '#000']],
                        ['tag' => 'circle', 'attrs' => ['cx' => 8, 'cy' => 8, 'r' => 2, 'fill' => '#f00']],
                    ]]]),
                array_merge(Spec::newElement('rect'), ['id' => 'e-rad', 'x' => 150, 'y' => 100, 'w' => 100, 'h' => 50,
                    'fill' => ['type' => 'radial', 'cx' => '30%', 'cy' => '40%', 'r' => '70%', 'stops' => [['o' => 0, 'c' => '#fff'], ['o' => 1, 'c' => '#000']]]]),
            ],
        ]],
    ];
    $r = Spec::buildDoc($proj, [], ['defaultFonts' => true]);
    $svg = $r['doc']->toSVG(0, ['textMode' => 'text']);
    ok('spec/diff-path', str_contains($svg, '<path d="M0 0 L120 120 L0 120 Z"'), 'path element must render its d');
    ok('spec/diff-path-scale', str_contains($svg, 'translate(10 10) scale(0.5 0.5)'), 'path group must map the stored bbox onto x/y/w/h');
    ok('spec/diff-poly', str_contains($svg, '<polygon points="0 0 80 0 40 40"'), 'points polygon must render its points');
    ok('spec/diff-poly-scale', str_contains($svg, 'translate(100 10) scale(1 1)'), 'points polygon group must map its bbox');
    ok('spec/diff-pattern', str_contains($svg, '<pattern') && str_contains($svg, '<rect') && str_contains($svg, '<circle'), 'pattern paint must replay its tile items');
    ok('spec/diff-pattern-url', (bool) preg_match('/fill="url\(#pt\d+-\d+\)"/', $svg), 'pattern fill must be a url(#pt..) reference');
    ok('spec/diff-radial', (bool) preg_match('/<radialGradient[^>]*cx="30%"[^>]*cy="40%"[^>]*r="70%"/', $svg), 'radial gradient must keep cx/cy/r');
    // paintOf fallbacks: pattern with no items, radial with no stops, unknown type.
    $p = testDoc()->addPage();
    ok('spec/paint-pattern-empty', (bool) preg_match('/^url\(#pt\d+-\d+\)$/', Spec::paintOf($p, ['type' => 'pattern', 'w' => 8, 'h' => 8, 'items' => []])));
    ok('spec/paint-radial-nostops', (bool) preg_match('/^url\(#rg\d+-\d+\)$/', Spec::paintOf($p, ['type' => 'radial', 'stops' => []])));
    eq('spec/paint-unknown', Spec::paintOf($p, ['type' => 'weird', 'color' => '#123']), '#123');
});

// ------------------------------------------------------- Document options ---

check('options/presets', function () {
    eq('options/default', DocOptions::resolve(), ['preset' => 'strict', 'validation' => 'strict', 'pagination' => 'auto', 'onOverflow' => 'error', 'missingFont' => 'error']);
    eq('options/lenient', DocOptions::resolve(['preset' => 'lenient']), ['preset' => 'lenient', 'validation' => 'lenient', 'pagination' => 'auto', 'onOverflow' => 'warn', 'missingFont' => 'warn']);
    eq('options/single-page', DocOptions::resolve(['preset' => 'single-page']), ['preset' => 'single-page', 'validation' => 'strict', 'pagination' => 'off', 'onOverflow' => 'error', 'missingFont' => 'error']);
    eq('options/draft', DocOptions::resolve(['preset' => 'draft']), ['preset' => 'draft', 'validation' => 'lenient', 'pagination' => 'off', 'onOverflow' => 'clip', 'missingFont' => 'warn']);
    eq('options/override', DocOptions::resolve(['preset' => 'draft', 'onOverflow' => 'error']), ['preset' => 'draft', 'validation' => 'lenient', 'pagination' => 'off', 'onOverflow' => 'error', 'missingFont' => 'warn']);
});
throws('options/bad-preset', fn () => DocOptions::resolve(['preset' => 'nope']), 'unknown preset');
throws('options/bad-enum', fn () => DocOptions::resolve(['pagination' => 'sometimes']), 'pagination must be one of');

check('options/validation', function () {
    throws('options/nan-strict', fn () => Folio::fromTemplate('invoice', ['x' => NAN]), 'validation error');
    $lenient = Folio::fromTemplate('invoice', ['x' => NAN], ['preset' => 'lenient']);
    ok('options/nan-lenient', count($lenient->pages) === 1 && count(array_filter($lenient->warnings(), fn ($w) => str_contains($w, 'NaN'))) === 1);
    // Strict Spec validation: a text element without text.content throws;
    // lenient renders it empty with a warning.
    $bad = ['name' => 'V', 'width' => 200, 'height' => 200, 'pages' => [['id' => 'p', 'elements' => [
        array_merge(Spec::newElement('text'), ['id' => 'e', 'text' => ['font' => 'Poppins']]),
    ]]]];
    throws('options/missing-content-strict', fn () => Spec::buildDoc($bad, [], ['defaultFonts' => true]), 'missing required field "text.content"');
    $lr = Spec::buildDoc($bad, [], ['defaultFonts' => true, 'preset' => 'lenient']);
    ok('options/missing-content-lenient', count($lr['warnings']) === 1 && str_contains($lr['warnings'][0], 'text.content'));
    // Wrong-typed geometry: strict throws, lenient coerces.
    $badNum = ['name' => 'V', 'width' => 200, 'height' => 200, 'pages' => [['id' => 'p', 'elements' => [
        array_merge(Spec::newElement('rect'), ['id' => 'e', 'x' => 'left']),
    ]]]];
    throws('options/bad-geometry-strict', fn () => Spec::buildDoc($badNum, [], ['defaultFonts' => true]), 'must be a number');
    $ln = Spec::buildDoc($badNum, [], ['defaultFonts' => true, 'preset' => 'lenient']);
    ok('options/bad-geometry-lenient', $ln['measured']['e']['w'] === 220);
    // Bad grade codes: report-card total outside 0–100, transcript grade 'Z'.
    throws('options/grade-total-strict', fn () => Folio::fromTemplate('report-card', ['subjects' => [['name' => 'Maths', 'ca' => 90, 'exam' => 80]]]), 'outside 0–100');
    $lg = Folio::fromTemplate('report-card', ['subjects' => [['name' => 'Maths', 'ca' => 90, 'exam' => 80]]], ['preset' => 'lenient']);
    ok('options/grade-total-lenient', count(array_filter($lg->warnings(), fn ($w) => str_contains($w, 'outside 0–100'))) === 1);
    throws('options/grade-code-strict', fn () => Folio::fromTemplate('transcript', ['semesters' => [['name' => 'S1', 'courses' => [['CS101', 'Intro', 3, 'Z']]]]]), 'bad grade code');
    $tg = Folio::fromTemplate('transcript', ['semesters' => [['name' => 'S1', 'courses' => [['CS101', 'Intro', 3, 'Z']]]]], ['preset' => 'lenient']);
    ok('options/grade-code-lenient', count(array_filter($tg->warnings(), fn ($w) => str_contains($w, 'bad grade code'))) === 1);
});

check('options/missing-font', function () use ($FONTS) {
    $reg = testRegistry($FONTS);
    $reg->missingFont = 'error';
    throws('options/missing-font-error', fn () => $reg->resolve('NoSuchFamily'), 'missing font');
    $reg2 = testRegistry($FONTS);
    eq('options/missing-font-warn', $reg2->resolve('NoSuchFamily')->family, 'Poppins');
    ok('options/missing-font-warn-log', count($reg2->warnings) === 1 && str_contains($reg2->warnings[0], 'NoSuchFamily'));
    // Through a document: the strict default throws, lenient warns + falls back.
    throws('options/doc-missing-font-error', fn () => (new Folio(['defaultFonts' => true]))->measureText('hi', ['font' => 'NoSuchFamily']), 'missing font');
    $d = new Folio(['defaultFonts' => true, 'preset' => 'lenient']);
    $d->measureText('hi', ['font' => 'NoSuchFamily']);
    ok('options/doc-missing-font-warn', count(array_filter($d->warnings(), fn ($w) => str_contains($w, 'NoSuchFamily'))) === 1);
});

check('options/pagination-move', function () {
    // A short text block that starts too low moves whole to a fresh page.
    $proj = ['name' => 'M', 'width' => 400, 'height' => 300, 'pages' => [['id' => 'p1', 'elements' => [
        array_merge(Spec::newElement('text'), ['id' => 'e1', 'x' => 10, 'y' => 285, 'w' => 200,
            'text' => ['content' => 'Moved down', 'font' => 'Poppins', 'size' => 16, 'weight' => 400, 'italic' => false, 'align' => 'left', 'lineHeight' => 1.3, 'letterSpacing' => 0, 'transform' => 'none', 'underline' => false, 'valign' => 'top']]),
    ]]]];
    $r = Spec::buildDoc($proj, [], ['defaultFonts' => true]);
    eq('options/pagination-move-pages', count($r['doc']->pages), 2);
    ok('options/pagination-move-p1', !str_contains($r['doc']->toSVG(0, ['textMode' => 'text']), 'Moved down'));
    ok('options/pagination-move-p2', str_contains($r['doc']->toSVG(1, ['textMode' => 'text']), 'Moved down'));
    ok('options/pagination-move-clean', !$r['overflowed'] && $r['warnings'] === []);
});

check('options/pagination-table', function () {
    // A long table paginates: rows continue onto a second page, header repeats.
    $rows = [];
    for ($i = 1; $i <= 30; $i++) {
        $rows[] = ['a' => "Row $i", 'b' => (string) $i, 'c' => '$1.00'];
    }
    $proj = ['name' => 'T', 'width' => 400, 'height' => 300, 'pages' => [['id' => 'p1', 'elements' => [
        array_merge(Spec::newElement('table'), ['id' => 'e1', 'x' => 10, 'y' => 10, 'w' => 380, 'rows' => $rows,
            'columns' => [['key' => 'a', 'title' => 'Item', 'width' => '2*', 'align' => 'left'], ['key' => 'b', 'title' => 'Qty', 'width' => 60, 'align' => 'center'], ['key' => 'c', 'title' => 'Price', 'width' => 80, 'align' => 'right']]]),
    ]]]];
    $r = Spec::buildDoc($proj, [], ['defaultFonts' => true]);
    ok('options/pagination-table-pages', count($r['doc']->pages) >= 2, count($r['doc']->pages) . ' pages');
    $all = implode('', array_map(fn ($i) => $r['doc']->toSVG($i, ['textMode' => 'text']), array_keys($r['doc']->pages)));
    ok('options/pagination-table-first', str_contains($all, 'Row 1'));
    ok('options/pagination-table-last', str_contains($all, 'Row 30'));
    ok('options/pagination-table-header', substr_count($all, 'Item') >= 2, 'header should repeat on the continuation page');
});

check('options/pagination-text-split', function () {
    // A text block taller than the page splits across pages.
    $text = trim(str_repeat('The quick brown fox jumps over the lazy dog. ', 40)) . ' ENDMARKER';
    $proj = ['name' => 'S', 'width' => 400, 'height' => 300, 'pages' => [['id' => 'p1', 'elements' => [
        array_merge(Spec::newElement('text'), ['id' => 'e1', 'x' => 10, 'y' => 10, 'w' => 300,
            'text' => ['content' => $text, 'font' => 'Poppins', 'size' => 16, 'weight' => 400, 'italic' => false, 'align' => 'left', 'lineHeight' => 1.3, 'letterSpacing' => 0, 'transform' => 'none', 'underline' => false, 'valign' => 'top']]),
    ]]]];
    $r = Spec::buildDoc($proj, [], ['defaultFonts' => true]);
    ok('options/pagination-split-pages', count($r['doc']->pages) >= 2, count($r['doc']->pages) . ' pages');
    $p1 = $r['doc']->toSVG(0, ['textMode' => 'text']);
    $p2 = $r['doc']->toSVG(1, ['textMode' => 'text']);
    ok('options/pagination-split-p1', str_contains($p1, 'quick brown fox'));
    ok('options/pagination-split-p2', str_contains($p2, 'lazy dog'));
    $last = $r['doc']->toSVG(count($r['doc']->pages) - 1, ['textMode' => 'text']);
    ok('options/pagination-split-tail', str_contains($last, 'ENDMARKER'));
    ok('options/pagination-split-not-dup', !str_contains($p1, 'ENDMARKER'), 'the tail must not also be on page 1');
});

check('options/overflow-modes', function () {
    $tall = ['name' => 'O', 'width' => 400, 'height' => 300, 'pages' => [['id' => 'p1', 'elements' => [
        array_merge(Spec::newElement('rect'), ['id' => 'e1', 'x' => 10, 'y' => 10, 'w' => 100, 'h' => 500]),
    ]]]];
    // single-page preset: pagination off + onOverflow error -> throws.
    throws('options/overflow-single-page', fn () => Spec::buildDoc($tall, [], ['defaultFonts' => true, 'preset' => 'single-page']), 'Folio overflow');
    // pagination off + warn: renders what fits, warns, marks overflowed.
    $w = Spec::buildDoc($tall, [], ['defaultFonts' => true, 'preset' => 'lenient']);
    eq('options/overflow-warn-pages', count($w['doc']->pages), 1);
    ok('options/overflow-warn-flag', $w['overflowed'] && $w['doc']->isOverflowed());
    ok('options/overflow-warn-log', count(array_filter($w['warnings'], fn ($x) => str_contains($x, 'overflow'))) === 1);
    // pagination off + clip: clips silently, no warning, not marked.
    $c = Spec::buildDoc($tall, [], ['defaultFonts' => true, 'preset' => 'draft']);
    eq('options/overflow-clip-pages', count($c['doc']->pages), 1);
    ok('options/overflow-clip-clean', !$c['overflowed'] && $c['warnings'] === []);
    // Even with pagination on, a single unbreakable element taller than a
    // page is governed by onOverflow.
    throws('options/overflow-unbreakable', fn () => Spec::buildDoc($tall, [], ['defaultFonts' => true]), 'Folio overflow');
});

// ----------------------------------------------------------------- Kit ---

eq('kit/initials', Kit::initials('Amara Nkemelu'), 'AN');
eq('kit/initials-ws', Kit::initials('  jean  paul '), 'JP');
check('kit/theme', function () {
    $themes = ['a' => ['x' => 1, 'y' => 2], 'b' => ['x' => 9, 'y' => 8]];
    eq('kit/theme-str', Kit::theme($themes, 'b', 'a'), ['x' => 9, 'y' => 8]);
    eq('kit/theme-fallback', Kit::theme($themes, 'zz', 'a'), ['x' => 1, 'y' => 2]);
    eq('kit/theme-merge', Kit::theme($themes, ['y' => 5], 'a'), ['x' => 1, 'y' => 5]);
});
eq('kit/money', Kit::money(1234.5), '$1,234.50');
eq('kit/money-eur', Kit::money(1234.5, '€'), '€1,234.50');
eq('kit/money-nan', Kit::money('abc'), '$NaN');
eq('kit/money-inf', Kit::money(INF), '$∞');
eq('kit/star-count', count(Kit::starPoints(0, 0, 10, 5, 6)), 12);
check('kit/gold', function () {
    $p = testDoc()->addPage();
    $g = Kit::goldGradient($p);
    ok('kit/gold', (bool) preg_match('/^url\(#lg\d+-\d+\)$/', $g), $g);
    // Two documents' gold gradients must not share an id (the
    // certificate-gold-steals-the-header bug).
    ok('kit/gold-unique', Kit::goldGradient(testDoc()->addPage()) !== $g);
});

// ------------------------------------------------------------- Laravel ---

// Minimal Illuminate stand-ins so the provider/facade/component stay testable
// with zero dependencies. Skipped automatically if illuminate/* is installed.
class FakeFolioSPBase
{
    public function __construct(public $app)
    {
    }

    public function mergeConfigFrom(string $path, string $key): void
    {
        $this->app['config']->set($key, array_merge(require $path, $this->app['config']->get($key, [])));
    }

    public function publishes(array $map, ?string $group = null): void
    {
        $cur = isset($this->app['_published']) ? $this->app['_published'] : [];
        $cur[$group] = $map;
        $this->app['_published'] = $cur;
    }
}
class FakeFolioFacadeBase
{
}
class FakeFolioComponentBase
{
}
if (!class_exists('Illuminate\Support\ServiceProvider')) {
    class_alias(FakeFolioSPBase::class, 'Illuminate\Support\ServiceProvider');
}
if (!class_exists('Illuminate\Support\Facades\Facade')) {
    class_alias(FakeFolioFacadeBase::class, 'Illuminate\Support\Facades\Facade');
}
if (!class_exists('Illuminate\View\Component')) {
    class_alias(FakeFolioComponentBase::class, 'Illuminate\View\Component');
}

class FakeFolioConfig
{
    public function __construct(private array $data = [])
    {
    }

    public function get(string $k, mixed $d = null): mixed
    {
        return $this->data[$k] ?? $d;
    }

    public function set(string $k, mixed $v): void
    {
        $this->data[$k] = $v;
    }
}
class FakeFolioApp implements ArrayAccess
{
    public array $bindings = [];
    public array $instances = [];
    public array $aliases = [];

    public function __construct(public array $storage = [])
    {
    }

    public function offsetExists(mixed $k): bool
    {
        return isset($this->storage[$k]);
    }

    public function offsetGet(mixed $k): mixed
    {
        if (!isset($this->storage[$k])) {
            throw new RuntimeException("Unknown service $k");
        }

        return $this->storage[$k];
    }

    public function offsetSet(mixed $k, mixed $v): void
    {
        $this->storage[$k] = $v;
    }

    public function offsetUnset(mixed $k): void
    {
        unset($this->storage[$k]);
    }

    public function singleton(string $k, callable $fn): void
    {
        $this->bindings[$k] = $fn;
    }

    public function alias(string $k, string $a): void
    {
        $this->aliases[$a] = $k;
    }

    public function make(string $k): mixed
    {
        $k = $this->aliases[$k] ?? $k;

        return $this->instances[$k] ??= ($this->bindings[$k])($this);
    }

    public function configPath(string $p = ''): string
    {
        return '/fake/config' . ($p !== '' ? "/$p" : '');
    }
}
class FakeFolioBlade
{
    public array $components = [];

    public function component(string $class, string $alias): void
    {
        $this->components[$alias] = $class;
    }
}
class FakeFolioResponses
{
    public array $macros = [];

    public function macro(string $name, callable $fn): void
    {
        $this->macros[$name] = $fn;
    }

    public function make(string $content, int $status, array $headers): array
    {
        return ['content' => $content, 'status' => $status, 'headers' => $headers];
    }
}
class FakeFolioView
{
    public function __construct(private string $html)
    {
    }

    public function make(string $view, array $data): static
    {
        return $this;
    }

    public function render(): string
    {
        return $this->html;
    }
}

// Core fromBlade (runs before the provider wires a global renderer).
throws('laravel/fromBlade-no-renderer', fn () => Folio::fromBlade('v'), 'No Blade renderer');
throws('laravel/factory-fromBlade-no-renderer', fn () => (new \Folio\Laravel\FolioFactory())->fromBlade('v'), 'No Blade renderer');
check('laravel/fromBlade-explicit', function () {
    $d = Folio::fromBlade('v', ['who' => 'X'], [], fn ($v, $d) => '<svg width="10" height="10"><text>{{who}}</text></svg>');
    eq('laravel/fromBlade-size', [$d->page(0)->width, $d->page(0)->height], [10.0, 10.0]);
    ok('laravel/fromBlade-bound', str_contains(El::serialize($d->page(0)->tree()), '>X<'));
});
check('laravel/setBladeRenderer', function () {
    Folio::setBladeRenderer(fn ($v, $d) => '<svg width="11" height="12"></svg>');
    $d = Folio::fromBlade('v');
    eq('laravel/setBladeRenderer-w', [$d->page(0)->width, $d->page(0)->height], [11.0, 12.0]);
    Folio::setBladeRenderer(null);
});
throws('laravel/fromBlade-reset', fn () => Folio::fromBlade('v'), 'No Blade renderer');

check('laravel/factory-make', function () {
    $doc = (new \Folio\Laravel\FolioFactory(['size' => 'Letter']))->make();
    $p = $doc->addPage();
    eq('laravel/factory-letter', [$p->width, $p->height], [816.0, 1056.0]);
    ok('laravel/factory-default-fonts', in_array('Lora', $doc->fonts->families(), true));
});
check('laravel/factory-merge', function () {
    $doc = (new \Folio\Laravel\FolioFactory(['title' => 'T', 'size' => 'Letter']))->make(['size' => 'A4']);
    eq('laravel/factory-options-win', [$doc->options['size'], $doc->info['title']], ['A4', 'T']);
});
check('laravel/factory-fonts', function () use ($FONTS) {
    $doc = (new \Folio\Laravel\FolioFactory([
        'defaultFonts' => false,
        'fonts' => ['TestFam' => $FONTS . 'Lora-Regular.ttf', 'TestArr' => ['regular' => $FONTS . 'Poppins-Regular.ttf']],
        'font_aliases' => ['sans-serif' => 'TestFam'],
    ]))->make();
    $fams = $doc->fonts->families();
    ok('laravel/factory-custom', in_array('TestFam', $fams, true) && in_array('TestArr', $fams, true));
    ok('laravel/factory-no-defaults', !in_array('Lora', $fams, true));
    eq('laravel/factory-alias', $doc->fonts->resolve('sans-serif')->family, 'TestFam');
});
check('laravel/factory-fromSVG', function () {
    $d = (new \Folio\Laravel\FolioFactory())->fromSVG('<svg width="10" height="20"><text x="1" y="2">{{v}}</text></svg>', ['v' => 'hi']);
    eq('laravel/factory-svg-size', [$d->page(0)->width, $d->page(0)->height], [10.0, 20.0]);
    ok('laravel/factory-svg-bound', str_contains($d->toSVG(), 'hi'));
});
check('laravel/factory-fromTemplate', function () {
    $d = (new \Folio\Laravel\FolioFactory())->fromTemplate('invoice');
    eq('laravel/factory-tpl', count($d->pages), 1);
});
check('laravel/factory-fromSpec', function () {
    $f = new \Folio\Laravel\FolioFactory();
    $d = $f->fromSpec(specProject(), ['name' => 'Ada', 'rows' => [['a' => 'r1']]]);
    eq('laravel/factory-spec', $d instanceof Folio, true);
    $r = $f->buildSpec(specProject(), ['name' => 'Ada', 'rows' => []]);
    eq('laravel/factory-spec-measured', array_keys($r['measured']), ['e1', 'e2', 'e4']);
});
check('laravel/factory-fromBlade', function () {
    $d = (new \Folio\Laravel\FolioFactory())->fromBlade('my.view', ['who' => 'Ada'], [], fn ($v, $d) => '<svg width="120" height="60"><text x="5" y="10">V:' . $v . ' {{who}}</text></svg>');
    eq('laravel/factory-blade-size', $d->page(0)->width, 120.0);
    ok('laravel/factory-blade-bound', str_contains($d->toSVG(), 'V:my.view Ada'));
});
check('laravel/factory-templates', function () {
    $f = new \Folio\Laravel\FolioFactory(['size' => 'A5']);
    eq('laravel/factory-config', $f->getConfig()['size'], 'A5');
    eq('laravel/factory-tpl-count', count($f->templates()), 6);
    eq('laravel/factory-tpl-one', $f->template('invoice')['title'], 'Invoice');
});
check('laravel/factory-fonts-false', function () {
    $d = (new \Folio\Laravel\FolioFactory(['fonts' => false]))->make();
    eq('laravel/factory-no-fonts', $d->fonts->families(), []);
});

check('laravel/provider', function () {
    $app = new FakeFolioApp([
        'config' => new FakeFolioConfig(['folio' => ['size' => 'Letter']]),
        'blade.compiler' => new FakeFolioBlade(),
        'view' => new FakeFolioView('<svg width="100" height="50"><text x="5" y="10">{{who}}</text></svg>'),
        'Illuminate\Contracts\Routing\ResponseFactory' => new FakeFolioResponses(),
    ]);
    $provider = new \Folio\Laravel\FolioServiceProvider($app);
    $provider->register();
    ok('laravel/singleton', isset($app->bindings[\Folio\Laravel\FolioFactory::class]));
    eq('laravel/alias', $app->aliases['folio'], \Folio\Laravel\FolioFactory::class);
    $cfg = $app['config']->get('folio');
    eq('laravel/config-merge', [$cfg['size'], $cfg['orientation'], $cfg['defaultFonts']], ['Letter', 'portrait', true]);
    $f1 = $app->make('folio');
    eq('laravel/resolves', [$f1 instanceof \Folio\Laravel\FolioFactory, $f1->getConfig()['size']], [true, 'Letter']);
    ok('laravel/singleton-memo', $app->make('folio') === $f1);
    $provider->boot();
    eq('laravel/component', $app['blade.compiler']->components['folio-page'], \Folio\Laravel\View\Components\Page::class);
    ok('laravel/macro', isset($app['Illuminate\Contracts\Routing\ResponseFactory']->macros['folio']));
    $pub = $app['_published']['folio-config'];
    ok('laravel/publishes', str_ends_with((string) array_key_first($pub), 'config/folio.php') && reset($pub) === '/fake/config/folio.php');
    // Global renderer wired: fromBlade now uses the view factory.
    $d = Folio::fromBlade('invoice.show', ['who' => 'Ada']);
    eq('laravel/wired-size', [$d->page(0)->width, $d->page(0)->height], [100.0, 50.0]);
    ok('laravel/wired-bound', str_contains(El::serialize($d->page(0)->tree()), '>Ada<'));
    $res = ($app['Illuminate\Contracts\Routing\ResponseFactory']->macros['folio'])(buildMini(), 'in"vo.pdf');
    eq('laravel/macro-headers', [$res['status'], $res['headers']['Content-Type'], $res['headers']['Content-Disposition']], [200, 'application/pdf', 'attachment; filename="invo.pdf"']);
    ok('laravel/macro-pdf', str_starts_with($res['content'], '%PDF-1.7'));
    Folio::setBladeRenderer(null);
});

check('laravel/component', function () {
    $c = new \Folio\Laravel\View\Components\Page(size: 'A4');
    $svg = $c->render();
    $w = Fmt::str(Folio::sizes()['A4'][0]);
    $h = Fmt::str(Folio::sizes()['A4'][1]);
    ok('laravel/comp-dims', str_contains($svg, 'width="' . $w . '" height="' . $h . '"') && str_contains($svg, 'viewBox="0 0 ' . $w . ' ' . $h . '"'));
    ok('laravel/comp-slot', str_contains($svg, '{!! $slot !!}'));
    ok('laravel/comp-no-bg', !str_contains($svg, '<rect'));
    $land = (new \Folio\Laravel\View\Components\Page(size: 'A4', orientation: 'landscape', background: '#fff'))->render();
    ok('laravel/comp-landscape', str_contains($land, 'width="' . $h . '" height="' . $w . '"'));
    ok('laravel/comp-bg', str_contains($land, '<rect') && str_contains($land, 'fill="#fff"'));
});
throws('laravel/component-bad-size', fn () => (new \Folio\Laravel\View\Components\Page(size: 'A9'))->render(), 'Unknown page size');

check('laravel/facade', function () {
    $m = new ReflectionMethod(\Folio\Laravel\Facades\Folio::class, 'getFacadeAccessor');
    eq('laravel/facade-accessor', $m->invoke(null), 'folio');
});

Folio::setBladeRenderer(null);

// --------------------------------------------------------------- done ---

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
