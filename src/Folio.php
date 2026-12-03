<?php

declare(strict_types=1);

namespace Folio;

use Folio\Builder\Page;
use Folio\Font\Registry as FontRegistry;
use Folio\Render\PdfRenderer;
use Folio\Render\SvgExporter;

/**
 * The document class. Build pages with the builder API (or import SVG
 * templates), register fonts, then export to SVG (one per page) or PDF.
 * Port of folio/src/folio.js.
 */
class Folio
{
    /** Page sizes in CSS px (96 dpi). A4 = 793.7 x 1122.5. */
    public static function sizes(): array
    {
        return [
            'A0' => [self::mm(841), self::mm(1189)], 'A1' => [self::mm(594), self::mm(841)],
            'A2' => [self::mm(420), self::mm(594)], 'A3' => [self::mm(297), self::mm(420)],
            'A4' => [self::mm(210), self::mm(297)], 'A5' => [self::mm(148), self::mm(210)],
            'A6' => [self::mm(105), self::mm(148)], 'B4' => [self::mm(250), self::mm(353)],
            'B5' => [self::mm(176), self::mm(250)],
            'Letter' => [816, 1056], 'Legal' => [816, 1344], 'Tabloid' => [1056, 1632],
            'Executive' => [696, 1008], 'Card' => [336, 192], 'ID' => [324, 204],
        ];
    }

    public static function mm(float|int $v): float
    {
        return $v * 96 / 25.4;
    }

    public static function cm(float|int $v): float
    {
        return self::mm($v * 10);
    }

    public static function inch(float|int $v): float
    {
        return $v * 96;
    }

    public static function pt(float|int $v): float
    {
        return $v * 96 / 72;
    }

    /** @var array<string,mixed> */
    public array $options;
    /** @var array{preset:string,validation:string,pagination:string,onOverflow:string,missingFont:string} */
    public array $docOptions;
    /** @var string[] Warnings recorded by this document (validation, overflow, missing font). */
    public array $warnings = [];
    public bool $overflowed = false;
    public FontRegistry $fonts;
    public TextLayout $layout;
    /** @var array{fontFamily:string,fontSize:float|int,color:string,lineHeight:float} */
    public array $defaults;
    /** @var array<string,mixed> */
    public array $info;
    /** @var Page[] */
    public array $pages = [];
    private int $id = 0;
    /** Process-wide document sequence (mirrors the JS engine's module-level `docSeq`). */
    private static int $docSeq = 0;
    private int $docId = 0;

    /**
     * @param array{size?:string|array{0:float,1:float}|array{width:float,height:float},orientation?:string,margin?:float|int|array,background?:string,defaults?:array,kerning?:bool,defaultFonts?:bool,fontRegistry?:FontRegistry,title?:string,author?:string,subject?:string,keywords?:string,creator?:string,preset?:string,validation?:string,pagination?:string,onOverflow?:string,missingFont?:string} $o
     */
    public function __construct(array $o = [])
    {
        $this->options = $o;
        $this->docOptions = DocOptions::resolve($o);
        $this->docId = ++self::$docSeq;
        $this->fonts = $o['fontRegistry'] ?? new FontRegistry(); // pass a shared registry to avoid re-parsing fonts per document
        $this->fonts->missingFont = $this->docOptions['missingFont'];
        $this->layout = new TextLayout($this->fonts, ($o['kerning'] ?? null) !== false);
        $this->defaults = array_merge(
            ['fontFamily' => 'sans-serif', 'fontSize' => 14, 'color' => '#1a1a1a', 'lineHeight' => 1.35],
            $o['defaults'] ?? []
        );
        $this->info = [
            'title' => $o['title'] ?? null, 'author' => $o['author'] ?? null,
            'subject' => $o['subject'] ?? null, 'keywords' => $o['keywords'] ?? null,
            'creator' => $o['creator'] ?? null,
        ];
        if (!empty($o['defaultFonts']) && !count($this->fonts->faces)) {
            $this->useDefaultFonts();
        }
    }

    /**
     * Unique id for a gradient / pattern / clip definition. Scoped to the
     * document (mirrors the JS engine's `_uid()` → `lg{docId}-{n}`), so two
     * documents embedded in one HTML page never collide on `lg1` — the
     * certificate-gold-steals-the-header bug.
     */
    public function uid(string $p): string
    {
        return $p . $this->docId . '-' . (++$this->id);
    }

    /** Warnings recorded by this document, including missing-font warnings from its registry. */
    public function warnings(): array
    {
        return [...$this->warnings, ...$this->fonts->warnings];
    }

    public function isOverflowed(): bool
    {
        return $this->overflowed;
    }

    public function addWarning(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function markOverflowed(): void
    {
        $this->overflowed = true;
    }

    // ---- fonts ------------------------------------------------------------------------------------

    /**
     * Register one font file. `source`: file path or bytes.
     *
     * @param array{weight?:int,style?:string} $o
     */
    public function addFont(string $family, string $source, array $o = []): static
    {
        $this->fonts->add($family, $source, $o);

        return $this;
    }

    /**
     * Register a family from several files: { regular, bold, italic, boldItalic, light, medium, semibold, black }.
     *
     * @param array<string,string> $files
     */
    public function addFontFamily(string $family, array $files): static
    {
        $map = [
            'thin' => [100], 'extralight' => [200], 'light' => [300], 'regular' => [400], 'medium' => [500],
            'semibold' => [600], 'bold' => [700], 'extrabold' => [800], 'black' => [900],
            'italic' => [400, 'italic'], 'lightItalic' => [300, 'italic'], 'mediumItalic' => [500, 'italic'],
            'boldItalic' => [700, 'italic'], 'blackItalic' => [900, 'italic'],
        ];
        foreach ($files as $k => $src) {
            if (!isset($map[$k])) {
                throw new \RuntimeException("Unknown font slot \"{$k}\"");
            }
            $this->fonts->add($family, $src, ['weight' => $map[$k][0], 'style' => $map[$k][1] ?? 'normal']);
        }

        return $this;
    }

    /** Map a generic CSS family name (serif, sans-serif, cursive, monospace...) to a registered family. */
    public function fontAlias(string $generic, string $family): static
    {
        $this->fonts->alias($generic, $family);

        return $this;
    }

    /** Register the bundled OFL fonts: Lora, Poppins, Playfair Display, Cinzel, Great Vibes, Pinyon Script. */
    public function useDefaultFonts(): static
    {
        $dir = dirname(__DIR__) . '/resources/fonts/';
        $f = fn ($n) => $dir . $n;
        $this->addFontFamily('Lora', ['regular' => $f('Lora-Regular.ttf'), 'bold' => $f('Lora-Bold.ttf'), 'italic' => $f('Lora-Italic.ttf'), 'boldItalic' => $f('Lora-BoldItalic.ttf')]);
        $this->addFontFamily('Poppins', ['light' => $f('Poppins-Light.ttf'), 'regular' => $f('Poppins-Regular.ttf'), 'medium' => $f('Poppins-Medium.ttf'), 'bold' => $f('Poppins-Bold.ttf'), 'italic' => $f('Poppins-Italic.ttf')]);
        $this->addFontFamily('Playfair Display', ['regular' => $f('PlayfairDisplay-Regular.ttf'), 'bold' => $f('PlayfairDisplay-Bold.ttf'), 'italic' => $f('PlayfairDisplay-Italic.ttf')]);
        $this->addFontFamily('Cinzel', ['regular' => $f('Cinzel-Regular.ttf'), 'bold' => $f('Cinzel-Bold.ttf')]);
        $this->addFont('Great Vibes', $f('GreatVibes-Regular.ttf'));
        $this->addFont('Pinyon Script', $f('PinyonScript-Regular.ttf'));
        foreach ([['serif', 'Lora'], ['sans-serif', 'Poppins'], ['system-ui', 'Poppins'], ['cursive', 'Great Vibes'], ['monospace', 'Poppins']] as [$g, $fam]) {
            $this->fontAlias($g, $fam);
        }
        if ($this->defaults['fontFamily'] === 'sans-serif') {
            $this->defaults['fontFamily'] = 'Poppins, sans-serif';
        }

        return $this;
    }

    // ---- pages --------------------------------------------------------------------------------------

    /** @param array<string,mixed> $o */
    public function addPage(array $o = []): Page
    {
        $opt = array_merge($this->options, $o);
        $size = $opt['size'] ?? 'A4';
        if (is_string($size)) {
            $sizes = self::sizes();
            if (!isset($sizes[$size])) {
                throw new \RuntimeException('Unknown page size "' . $size . '". Known: ' . implode(', ', array_keys($sizes)));
            }
            [$w, $h] = $sizes[$size];
        } elseif (is_array($size) && array_is_list($size)) {
            [$w, $h] = $size;
        } else {
            $w = $size['width'];
            $h = $size['height'];
        }
        if (($opt['orientation'] ?? null) === 'landscape' && $w < $h) {
            [$w, $h] = [$h, $w];
        }
        if (($opt['orientation'] ?? null) === 'portrait' && $w > $h) {
            [$w, $h] = [$h, $w];
        }
        $page = new Page($this, ['width' => $w, 'height' => $h, 'margin' => self::normMargin($opt['margin'] ?? 48), 'background' => $opt['background'] ?? null]);
        $this->pages[] = $page;

        return $page;
    }

    /**
     * Add a page from SVG markup. With `data`, {{placeholders}} / {{#each}} / {{#if}} blocks are filled in first.
     *
     * @param array<string,mixed>|object|null $data
     */
    public function addSVGPage(string $svg, array|object|null $data = null): Page
    {
        $root = El::parse($data ? Binder::bindTemplate($svg, $data, ['strict' => $this->docOptions['validation'] === 'strict']) : $svg);
        if ($root->tag !== 'svg') {
            throw new \RuntimeException('Root element must be <svg>');
        }
        $vb = isset($root->attrs['viewBox']) ? array_map('floatval', preg_split('/[\s,]+/', trim($root->attrs['viewBox'])) ?: []) : null;
        $width = isset($root->attrs['width']) ? Style::length($root->attrs['width'], 16, $vb ? $vb[2] : 794) : ($vb ? $vb[2] : 794);
        $height = isset($root->attrs['height']) ? Style::length($root->attrs['height'], 16, $vb ? $vb[3] : 1123) : ($vb ? $vb[3] : 1123);
        $root->attrs['xmlns'] = 'http://www.w3.org/2000/svg';
        $page = new Page($this, ['width' => $width, 'height' => $height, 'margin' => self::normMargin($this->options['margin'] ?? 48), 'root' => $root]);
        $this->pages[] = $page;

        return $page;
    }

    /** @param array<string,mixed>|object|null $data @param array<string,mixed> $options */
    public static function fromSVG(string $svg, array|object|null $data = null, array $options = []): static
    {
        $d = new static($options);
        $d->addSVGPage($svg, $data);

        return $d;
    }

    /** @var ?callable(string,array):string */
    private static $bladeRenderer = null;

    /**
     * Set the Blade view renderer used by fromBlade(). The Laravel service
     * provider wires this automatically; standalone users can pass any
     * `fn ($view, $data): string` (or pass $renderer per call).
     */
    public static function setBladeRenderer(?callable $fn): void
    {
        self::$bladeRenderer = $fn;
    }

    /**
     * Document from a rendered Blade view (the view must output an <svg> root,
     * e.g. via <x-folio-page>). $data is ALSO bound to {{placeholders}} left
     * in the output, so Blade-escaped @{{ }} sequences keep working.
     */
    public static function fromBlade(string $view, array $data = [], array $options = [], ?callable $renderer = null): static
    {
        $renderer ??= self::$bladeRenderer;
        if ($renderer === null && function_exists('view')) {
            $renderer = static fn (string $v, array $d): string => view($v, $d)->render();
        }
        if ($renderer === null) {
            throw new \RuntimeException('No Blade renderer available. In Laravel this is wired automatically (FolioServiceProvider); otherwise pass a $renderer or call Folio::setBladeRenderer().');
        }

        return static::fromSVG($renderer($view, $data), $data, $options);
    }

    public function page(int $i): ?Page
    {
        return $this->pages[$i] ?? null;
    }

    /** @param callable(Page,int,int):void $fn */
    public function eachPage(callable $fn): static
    {
        foreach ($this->pages as $i => $p) {
            $fn($p, $i, count($this->pages));
        }

        return $this;
    }

    /**
     * Measure wrapped text with the document's fonts (no page needed).
     *
     * @param string|array $content
     * @param array<string,mixed> $o
     */
    public function measureText(string|array $content, array $o = []): array
    {
        $p = $this->pages[0] ?? $this->addPage();

        return $p->measureText($content, $o);
    }

    // ---- export ---------------------------------------------------------------------------------------

    protected function resolved(Page $page): El
    {
        $tree = $page->tree();

        return TreeResolver::resolveTree($tree, Style::root(), new StyleSheet($tree), $this->layout);
    }

    /**
     * Export one page as an SVG string.
     *
     * @param array{textMode?:string,embedFonts?:bool,pretty?:bool} $o
     *   textMode 'path' (default): text becomes outlines, identical in every viewer.
     *   textMode 'text': live <text> with the used fonts embedded (selectable, editable, larger file).
     */
    public function toSVG(int $index = 0, array $o = []): string
    {
        $page = $this->pages[$index] ?? null;
        if (!$page) {
            throw new \RuntimeException("No page {$index}");
        }

        return SvgExporter::export($this->resolved($page), array_merge(['fonts' => $this->fonts, 'layout' => $this->layout], $o));
    }

    /** @param array<string,mixed> $o @return string[] */
    public function toSVGs(array $o = []): array
    {
        return array_map(fn ($_, $i) => $this->toSVG($i, $o), $this->pages, array_keys($this->pages));
    }

    /** Export all pages as one PDF (bytes). Fonts are embedded as subsets. */
    public function toPDF(array $o = []): string
    {
        if (!count($this->pages)) {
            throw new \RuntimeException('Document has no pages');
        }
        $r = new PdfRenderer(['fonts' => $this->fonts, 'layout' => $this->layout, 'info' => array_merge($this->info, $o)]);

        return $r->render(array_map(fn ($p) => $this->resolved($p), $this->pages));
    }

    /** Write the PDF to disk. */
    public function savePDF(string $path, array $o = []): string
    {
        file_put_contents($path, $this->toPDF($o));

        return $path;
    }

    /**
     * Write SVGs. Single page -> `path`; several -> `name-1.svg`, `name-2.svg`...
     *
     * @return string[]
     */
    public function saveSVG(string $path, array $o = []): array
    {
        $out = [];
        foreach ($this->pages as $i => $_) {
            // limit 1: without it PHP also replaces the zero-width match at the end (JS replaces first match only).
            $p = count($this->pages) === 1 ? $path : preg_replace('/(\.svg)?$/', '-' . ($i + 1) . '.svg', $path, 1);
            file_put_contents($p, $this->toSVG($i, $o));
            $out[] = $p;
        }

        return $out;
    }

    // ---- templates ------------------------------------------------------------------------------------

    /**
     * Register (or override) a template: { title, description, sample, size?, render(doc, data, options) }.
     *
     * @param array{title:string,description?:string,sample?:array,docOptions?:array,render:callable} $def
     */
    public static function registerTemplate(string $name, array $def): void
    {
        Templates::register($name, $def);
    }

    public static function templates(): array
    {
        return Templates::list();
    }

    public static function template(string $name): array
    {
        return Templates::get($name);
    }

    /**
     * Render a library template to a new document.
     *
     * @param string $name e.g. 'certificate', 'letter', 'report-card', 'transcript', 'invoice'
     * @param array<string,mixed> $data Overrides merged over the template's sample data
     * @param array<string,mixed> $options Folio constructor options (size, margin, title...) plus template options (theme, ...)
     */
    public static function fromTemplate(string $name, array $data = [], array $options = []): static
    {
        $t = self::template($name);
        $resolved = DocOptions::resolve($options);
        $warnings = [];
        // Strict validation rejects NaN / infinite data values; lenient
        // coerces them to '' with a warning. Nulls stay: they mark
        // optional fields (logo, signature, …), not bad data.
        $data = DocOptions::scanData(array_merge($t['sample'] ?? [], $data), $resolved['validation'], $warnings);
        $doc = new static(array_merge($t['docOptions'] ?? [], ['defaultFonts' => ($options['fonts'] ?? null) !== false], $options));
        $doc->warnings = [...$doc->warnings, ...$warnings];
        // Hand the templates the resolved options (validation, preset, …)
        // alongside the caller's own options (theme, …).
        ($t['render'])($doc, $data, array_merge($resolved, $options));

        return $doc;
    }

    /** @param float|int|array<string|int,float|int> $m */
    public static function normMargin(float|int|array $m = 48): array
    {
        if (is_int($m) || is_float($m)) {
            return ['top' => $m, 'right' => $m, 'bottom' => $m, 'left' => $m];
        }
        if (array_is_list($m)) {
            return count($m) === 2
                ? ['top' => $m[0], 'right' => $m[1], 'bottom' => $m[0], 'left' => $m[1]]
                : ['top' => $m[0] ?? null, 'right' => $m[1] ?? null, 'bottom' => $m[2] ?? null, 'left' => $m[3] ?? null];
        }

        return array_merge(['top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0], $m);
    }
}
