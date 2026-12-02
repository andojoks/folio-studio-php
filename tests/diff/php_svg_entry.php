<?php
require '/app/tests/bootstrap.php';
use Folio\El;
use Folio\Font\Registry as FontRegistry;
use Folio\TextLayout;
use Folio\TreeResolver;
use Folio\StyleSheet;
use Folio\Style;
use Folio\Render\SvgExporter;
$fonts = new FontRegistry();
$D = '/app/resources/fonts/';
$fonts->add('Poppins', $D . 'Poppins-Regular.ttf', ['weight' => 400]);
$fonts->add('Poppins', $D . 'Poppins-Bold.ttf', ['weight' => 700]);
$fonts->add('Poppins', $D . 'Poppins-Italic.ttf', ['weight' => 400, 'style' => 'italic']);
$fonts->add('Lora', $D . 'Lora-Regular.ttf', ['weight' => 400]);
$fonts->add('Playfair Display', $D . 'PlayfairDisplay-Italic.ttf', ['weight' => 400, 'style' => 'italic']);
$fonts->alias('sans-serif', 'Poppins');
$fonts->alias('serif', 'Lora');
$layout = new TextLayout($fonts, true);
$src = str_replace('__IMGFILE__', '/app/imgfile.png', file_get_contents('/app/fixture.svg'));
$tree = El::parse($src);
$resolved = TreeResolver::resolveTree($tree, Style::root(), new StyleSheet($tree), $layout);
@mkdir('/app/svgout');
foreach ([['path', []], ['text', ['textMode' => 'text']], ['text-noembed', ['textMode' => 'text', 'embedFonts' => false]], ['pretty', ['pretty' => true]]] as [$name, $o]) {
  $s = SvgExporter::export($resolved, array_merge(['fonts' => $fonts, 'layout' => $layout], $o));
  file_put_contents("/app/svgout/$name.svg", $s);
  echo "$name " . strlen($s) . "\n";
}
