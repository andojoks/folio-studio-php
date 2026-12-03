<?php

declare(strict_types=1);

namespace Folio\Laravel;

use Folio\Folio;
use Folio\Font\Registry as FontRegistry;
use Folio\Spec;

/**
 * Framework-agnostic document factory. In Laravel this is the `folio`
 * singleton (see FolioServiceProvider + config/folio.php); it can also be
 * used standalone: `new FolioFactory(['size' => 'Letter'])`.
 */
class FolioFactory
{
    /** @param array<string,mixed> $config */
    public function __construct(private array $config = [])
    {
    }

    /** @return array<string,mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    /** New empty document with the configured defaults. */
    public function make(array $options = []): Folio
    {
        return $this->fonted(new Folio($this->options($options)));
    }

    /** Document from SVG markup ({{placeholders}} bound from $data). */
    public function fromSVG(string $svg, array|object|null $data = null, array $options = []): Folio
    {
        return $this->fonted(Folio::fromSVG($svg, $data, $this->options($options)));
    }

    /** Document from a library template (certificate, invoice, ...). */
    public function fromTemplate(string $name, array $data = [], array $options = []): Folio
    {
        return $this->fonted(Folio::fromTemplate($name, $data, $this->options($options)));
    }

    /**
     * Document from a designer-project array (folio-studio canvas JSON).
     *
     * @param array<string,mixed> $project
     * @param array{raw?:bool}|array<string,mixed> $options
     */
    public function fromSpec(array $project, mixed $data = [], array $options = []): Folio
    {
        return $this->buildSpec($project, $data, $options)['doc'];
    }

    /**
     * Like fromSpec() but also returns per-element measured sizes.
     *
     * @param array<string,mixed> $project
     * @param array{raw?:bool}|array<string,mixed> $options
     * @return array{doc:Folio,measured:array<string,array{w:float,h:float}>}
     */
    public function buildSpec(array $project, mixed $data = [], array $options = []): array
    {
        $o = $this->options($options);
        $r = Spec::buildDoc($project, $data, [
            'raw' => $o['raw'] ?? false,
            'fontRegistry' => $o['fontRegistry'] ?? new FontRegistry(),
            'defaultFonts' => $o['defaultFonts'] ?? true,
            'preset' => $o['preset'] ?? null,
            'validation' => $o['validation'] ?? null,
            'pagination' => $o['pagination'] ?? null,
            'onOverflow' => $o['onOverflow'] ?? null,
            'missingFont' => $o['missingFont'] ?? null,
        ]);
        $this->fonted($r['doc']);

        return $r;
    }

    /**
     * Document from a rendered Blade view (the view must output an <svg> root,
     * e.g. via <x-folio-page>). $data is ALSO bound to any {{placeholders}}
     * left in the output, so Blade-escaped @{{ }} sequences keep working.
     */
    public function fromBlade(string $view, array $data = [], array $options = [], ?callable $renderer = null): Folio
    {
        return $this->fonted(Folio::fromBlade($view, $data, $this->options($options), $renderer));
    }

    /** @return list<array{name:string,title:string,description?:string}> */
    public function templates(): array
    {
        return Folio::templates();
    }

    /** @return array<string,mixed> */
    public function template(string $name): array
    {
        return Folio::template($name);
    }

    /** @param array<string,mixed> $def */
    public function registerTemplate(string $name, array $def): void
    {
        Folio::registerTemplate($name, $def);
    }

    /** @param array<string,mixed> $options @return array<string,mixed> */
    private function options(array $options): array
    {
        $cfg = $this->config;
        $doc = [];
        foreach (['size', 'orientation', 'margin', 'background', 'defaults', 'kerning', 'fontRegistry', 'title', 'author', 'subject', 'keywords', 'creator', 'defaultFonts', 'fonts', 'raw', 'preset', 'validation', 'pagination', 'onOverflow', 'missingFont'] as $k) {
            if (array_key_exists($k, $cfg)) {
                $doc[$k] = $cfg[$k];
            }
        }

        $merged = array_merge($doc, $options);
        if (!array_key_exists('defaultFonts', $merged)) {
            // Out-of-box fonts, unless explicitly disabled (or via 'fonts' => false).
            $merged['defaultFonts'] = ($merged['fonts'] ?? null) !== false;
        }

        return $merged;
    }

    private function fonted(Folio $doc): Folio
    {
        $fonts = $this->config['fonts'] ?? [];
        if (is_array($fonts)) {
            foreach ($fonts as $family => $files) {
                if (is_array($files)) {
                    $doc->addFontFamily((string) $family, $files);
                } else {
                    $doc->addFont((string) $family, (string) $files);
                }
            }
        }
        foreach ($this->config['font_aliases'] ?? [] as $generic => $family) {
            $doc->fontAlias((string) $generic, (string) $family);
        }

        return $doc;
    }
}
