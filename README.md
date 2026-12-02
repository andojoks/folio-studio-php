# folio-studio-php

Folio document engine for PHP — build pages programmatically, from SVG templates, designer-project arrays, or Blade views, and export PDF + SVG. Zero runtime dependencies (PHP 8.1+, mbstring, zlib, json). A byte-parity port of the JavaScript engine in `../folio/src`.

## Install

```bash
composer require andojoks/folio-studio-php
```

## Quickstart

```php
use Folio\Folio;

$doc = new Folio(['defaultFonts' => true, 'title' => 'Hello']);
$page = $doc->addPage();                       // A4 portrait, 48px margin
$page->text('Hello AV 123', 50, 100, ['size' => 24, 'font' => 'Poppins', 'bold' => true]);
$page->textBlock("Wrapped paragraph…", ['x' => 50, 'y' => 140, 'width' => 400, 'size' => 14]);
$page->table([
    'x' => 50, 'y' => 300, 'width' => 500,
    'columns' => [['key' => 'item', 'title' => 'Item', 'width' => '2*'], ['key' => 'qty', 'title' => 'Qty']],
    'rows' => [['item' => 'Widget', 'qty' => 3]],
]);
$doc->savePDF(__DIR__ . '/hello.pdf');         // or ->toPDF() / ->toSVG() / ->toSVGs()
```

Other entry points:

```php
Folio::fromSVG($svg, $data);                   // SVG template + {{placeholders}} / {{#each}} / {{#if}}
Folio::fromTemplate('invoice', $data);         // certificate, letter, report-card, transcript, invoice, id-card
Spec::buildDoc($project, $data)['doc'];        // folio-studio designer JSON
Folio::fromBlade('invoice.show', $data);       // Blade view rendering an <svg> root (see below)
```

## Laravel

Auto-discovery registers the service provider + `Folio` facade alias.

```php
use Folio\Laravel\Facades\Folio;

// Controller: Blade view -> PDF download
$doc = Folio::fromBlade('invoice.show', ['invoice' => $invoice], ['title' => 'INV-1']);
return response()->folio($doc, 'inv-1.pdf');
```

Blade views output one `<svg>` root per page via the component (full example in `examples/laravel`):

```blade
<x-folio-page size="A4" background="#ffffff">
  <text x="48" y="70" font-size="34">{{ $invoice['number'] }}</text>
  @foreach ($invoice['items'] as $item)
    …
  @endforeach
</x-folio-page>
```

Config (`php artisan vendor:publish --tag=folio-config`):

```php
// config/folio.php
return [
    'size' => 'A4', 'orientation' => 'portrait', 'margin' => 48,
    'title' => null, 'author' => null,
    'defaultFonts' => true,                    // bundled OFL fonts
    'fonts' => ['Brand' => ['regular' => resource_path('fonts/Brand-Regular.ttf')]],
    'font_aliases' => ['sans-serif' => 'Brand'],
];
```

Notes:

- `$data` passed to `fromBlade()` is also bound to `{{ }}` placeholders left in the rendered SVG, so Blade-escaped `@{{ }}` sequences keep working with folio filters (`upper`, `currency`, `date`, …).
- `response()->folio($doc, $filename)` / `Response::folio(...)` returns a PDF download response.
- Outside Laravel, `Folio::fromBlade()` works with any renderer: `Folio::setBladeRenderer(fn ($view, $data) => …)` or the per-call `$renderer` argument.

## Testing

Zero-dependency suite (works with plain `php`, no PHPUnit needed):

```bash
composer test          # php tests/run.php  — 529 assertions, must stay green
```

The suite differentially pins the port against the JS engine: committed corpora under `tests/diff` (toFixed, filters, fonts, layout, images, PDF/SVG/builder/spec/template references), golden PDFs/SVGs under `tests/fixtures`, plus hand-written unit tests including the Laravel integration (via Illuminate test doubles).

## License

MIT.
