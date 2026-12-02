<?php
require '/app/tests/bootstrap.php';
use Folio\Folio;
$cases = [
  ['certificate', [], []],
  ['certificate', [], ['theme' => 'emerald']],
  ['certificate', ['recipient' => 'Jean-Baptiste L.', 'signatories' => [['name' => 'Solo', 'role' => 'Director']]], ['theme' => ['accent' => '#123456']]],
  ['letter', [], []],
  ['letter', [], ['theme' => 'plum']],
  ['letter', ['paragraphs' => ['Short.'], 'enclosures' => ''], []],
  ['report-card', [], []],
  ['report-card', [], ['theme' => 'forest']],
  ['transcript', [], []],
  ['transcript', [], ['theme' => 'green']],
  ['invoice', [], []],
  ['invoice', [], ['theme' => 'slate']],
  ['invoice', ['status' => 'PAID', 'taxRate' => 0.1925, 'discount' => 0], []],
  ['id-card', [], []],
  ['id-card', [], ['theme' => 'amber']],
];
@mkdir('/app/tout');
foreach ($cases as [$name, $data, $options]) {
  $doc = Folio::fromTemplate($name, $data, $options);
  $pdf = $doc->toPDF(['date' => new DateTimeImmutable('2026-05-06T07:08:09Z')]);
  // match JS JSON.stringify length keys: {} -> 2, key order matters
  $tag = $name . '_' . strlen(json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '_' . strlen(json_encode((object) $options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  file_put_contents("/app/tout/$tag.pdf", $pdf);
  echo "$tag pages: " . count($doc->pages) . ' bytes: ' . strlen($pdf) . "\n";
}
