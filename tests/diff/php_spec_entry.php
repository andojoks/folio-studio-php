<?php
require '/app/tests/bootstrap.php';
use Folio\El;
use Folio\Folio;
use Folio\Spec;
use Folio\StyleSheet;
use Folio\Style;
use Folio\TreeResolver;
$DATAURI = 'data:image/png;base64,' . base64_encode(file_get_contents('/app/fixtures/rgba8.png'));
$data = [
  'name' => 'Ada Lovelace', 'amount' => 1234.5, 'day' => '2026-06-01',
  'photo' => $DATAURI,
  'user' => ['address' => ['city' => 'Douala']],
  'items' => [['a' => 'Bound one', 'b' => '3', 'c' => '$9.99'], ['a' => 'Bound two', 'b' => '7', 'c' => '$1.25']],
];
$grad = ['type' => 'linear', 'angle' => 45, 'stops' => [['o' => 0, 'c' => '#ff0000'], ['o' => 0.5, 'c' => '#00ff00', 'a' => 0.5], ['o' => 1, 'c' => '#0000ff']]];
$gradR = ['type' => 'radial', 'stops' => [['o' => 0, 'c' => '#ffffff'], ['o' => 1, 'c' => '#000000']]];
$n = 0;
$el = function ($type, $over) use (&$n) { return array_merge(Spec::newElement($type), ['id' => 'e' . (++$n)], $over); };
$P = [
  'name' => 'Spec É2É', 'width' => 600, 'height' => 800, 'fonts' => [], 'data' => $data,
  'pages' => [
    ['id' => 'pg1', 'background' => ['type' => 'solid', 'color' => '#fafafa'], 'elements' => [
      $el('rect', ['x' => 10, 'y' => 10, 'w' => 120, 'h' => 80, 'fill' => $grad, 'radius' => 12, 'stroke' => ['color' => '#111', 'width' => 2, 'dash' => '6 3'], 'rotate' => 15, 'opacity' => 0.9]),
      $el('ellipse', ['x' => 150, 'y' => 10, 'w' => 100, 'h' => 70, 'fill' => $gradR]),
      $el('line', ['x' => 10, 'y' => 120, 'w' => 200, 'stroke' => ['color' => 'navy', 'width' => 4, 'dash' => '2,2']]),
      $el('polygon', ['x' => 280, 'y' => 10, 'w' => 90, 'h' => 90, 'sides' => 5, 'inner' => 0.5, 'fill' => ['type' => 'solid', 'color' => '#10b981']]),
      $el('polygon', ['x' => 380, 'y' => 10, 'w' => 90, 'h' => 90, 'sides' => 6, 'inner' => 1, 'fill' => ['type' => 'solid', 'color' => '#f59e0b'], 'stroke' => ['color' => '#7c2d12', 'width' => 1.5, 'dash' => '']]),
      $el('text', ['x' => 10, 'y' => 140, 'w' => 250, 'autoH' => true, 'fill' => ['type' => 'solid', 'color' => '#111827'],
        'text' => ['content' => 'Hello {{name | upper}}, {{amount | currency EUR}} on {{day | date}}!', 'font' => 'Poppins', 'size' => 20, 'weight' => 700, 'italic' => true, 'align' => 'center', 'lineHeight' => 1.4, 'letterSpacing' => 1, 'transform' => 'none', 'underline' => true, 'valign' => 'top']]),
      $el('text', ['x' => 280, 'y' => 140, 'w' => 200, 'h' => 90, 'autoH' => false, 'fill' => ['type' => 'solid', 'color' => '#333'],
        'text' => ['content' => 'City: {{user.address.city}} / {{missing.deep}}.', 'font' => 'Lora', 'size' => 14, 'weight' => 400, 'italic' => false, 'align' => 'right', 'lineHeight' => 1.5, 'letterSpacing' => 0, 'transform' => 'upper', 'underline' => false, 'valign' => 'middle']]),
      $el('image', ['x' => 10, 'y' => 260, 'w' => 120, 'h' => 90, 'src' => $DATAURI, 'fit' => 'cover', 'clip' => 'circle']),
      $el('image', ['x' => 150, 'y' => 260, 'w' => 120, 'h' => 90, 'src' => '{{photo}}', 'fit' => 'contain', 'clip' => 10]),
      $el('image', ['x' => 290, 'y' => 260, 'w' => 120, 'h' => 90, 'src' => '{{missing.img}}', 'fit' => 'contain', 'clip' => 0]),
      $el('table', ['x' => 10, 'y' => 380, 'w' => 560, 'font' => 'Poppins', 'fontSize' => 11, 'color' => '#111827', 'padding' => 7,
        'columns' => [['key' => 'a', 'title' => 'Item', 'width' => '2*', 'align' => 'left'], ['key' => 'b', 'title' => 'Qty', 'width' => '60', 'align' => 'center'], ['key' => 'c', 'title' => 'Price', 'width' => 80, 'align' => 'right']],
        'rows' => [['a' => 'First item', 'b' => '2', 'c' => '$10.00'], ['a' => 'Second item', 'b' => '1', 'c' => '$24.50']], 'rowsKey' => '',
        'headerFill' => '#1e293b', 'headerColor' => '#ffffff', 'zebra' => '#f3f4f6', 'border' => '#e5e7eb']),
      $el('rect', ['x' => 10, 'y' => 700, 'w' => 50, 'h' => 50, 'hidden' => true, 'fill' => ['type' => 'solid', 'color' => '#000']]),
    ]],
    ['id' => 'pg2', 'background' => $grad, 'elements' => [
      $el('table', ['x' => 20, 'y' => 20, 'w' => 540, 'font' => 'Lora', 'fontSize' => 10, 'color' => '#222', 'padding' => 5,
        'columns' => [['key' => 'a', 'title' => 'A', 'width' => '1*', 'align' => 'left'], ['key' => 'b', 'title' => 'B', 'width' => '1*', 'align' => 'left'], ['key' => 'c', 'title' => 'C', 'width' => '1*', 'align' => 'left']],
        'rows' => [], 'rowsKey' => 'items', 'headerFill' => '#333', 'headerColor' => '#fff', 'zebra' => '', 'border' => '#ccc']),
      $el('rect', ['x' => 20, 'y' => 400, 'w' => 100, 'h' => 60, 'fill' => null, 'stroke' => ['color' => 'red', 'width' => 0, 'dash' => ''], 'rotate' => -10]),
    ]],
  ],
];
$shared = new \Folio\Font\Registry();
(new Folio(['fontRegistry' => $shared]))->useDefaultFonts();
$r = Spec::buildDoc($P, $data, ['fontRegistry' => $shared]);
$doc = $r['doc'];
$trees = [];
foreach ($doc->pages as $pg) { $t = $pg->tree(); $trees[] = El::serialize(TreeResolver::resolveTree($t, Style::root(), new StyleSheet($t), $doc->layout)); }
@mkdir('/app/sout');
file_put_contents('/app/sout/trees.json', json_encode($trees));
file_put_contents('/app/sout/measured.json', json_encode($r['measured']));
file_put_contents('/app/sout/out.pdf', $doc->toPDF(['date' => new DateTimeImmutable('2026-07-08T09:10:11Z')]));
echo 'spec pages: ' . count($doc->pages) . ' pdf: ' . filesize('/app/sout/out.pdf') . "\n";
