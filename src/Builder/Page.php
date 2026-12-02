<?php

declare(strict_types=1);

namespace Folio\Builder;

use Folio\El;
use Folio\Folio;
use Folio\Util\Fmt;

class Page extends Canvas
{
    public El $root;
    public bool $imported;
    public float $width;
    public float $height;
    /** @var array{top:float,right:float,bottom:float,left:float} */
    public array $margin;
    public El $defs;
    /** @var Layer[] */
    public array $layers = [];
    public ?Layer $main = null;

    /** @param array{width?:float,height?:float,margin?:array,background?:string,root?:El} $o */
    public function __construct(Folio $doc, array $o = [])
    {
        $d = $doc->defaults;
        $width = $o['width'] ?? null;
        $height = $o['height'] ?? null;
        $root = $o['root'] ?? null;
        $r = $root ?? new El('svg', [
            'xmlns' => 'http://www.w3.org/2000/svg',
            'width' => Fmt::fmt($width ?? 0), 'height' => Fmt::fmt($height ?? 0),
            'viewBox' => '0 0 ' . Fmt::fmt($width ?? 0) . ' ' . Fmt::fmt($height ?? 0),
            'font-family' => $d['fontFamily'], 'font-size' => Fmt::fmt($d['fontSize']),
            'fill' => $d['color'], 'line-height' => Fmt::jsString($d['lineHeight']),
        ]);
        parent::__construct($doc, null, $r, [$r]);
        $this->page = $this;
        $this->root = $r;
        $this->imported = $root !== null;
        // Mirror JS `width ?? parseFloat(attrs.width) ?? 0` (NaN is not nullish).
        $pw = isset($r->attrs['width']) ? Fmt::parseFloat($r->attrs['width']) : NAN;
        $ph = isset($r->attrs['height']) ? Fmt::parseFloat($r->attrs['height']) : NAN;
        $this->width = $width ?? $pw ?? 0;
        $this->height = $height ?? $ph ?? 0;
        $this->margin = $o['margin'] ?? ['top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0];
        $this->defs = new El('defs');
        if ($root === null) {
            $r->children[] = $this->defs;
            $this->main = new Layer($doc, $this, new El('g', ['data-layer' => 'main']), [$r], 'main', 0);
            $r->children[] = $this->main->el;
            $this->layers[] = $this->main;
            $this->el = $this->main->el;
            $this->chain = [$r, $this->main->el]; // Page draws into its main layer
            if (!empty($o['background'])) {
                $this->background($o['background']);
            }
        } else {
            array_unshift($r->children, $this->defs);
        }
    }

    /** The printable area inside the margins. */
    public function box(): array
    {
        $m = $this->margin;

        return [
            'x' => $m['left'], 'y' => $m['top'],
            'width' => $this->width - $m['left'] - $m['right'],
            'height' => $this->height - $m['top'] - $m['bottom'],
            'right' => $this->width - $m['right'], 'bottom' => $this->height - $m['bottom'],
        ];
    }

    /** Full-page background (color, gradient url, or pattern url) on the lowest layer. */
    public function background(string $fill): static
    {
        $l = null;
        foreach ($this->layers as $x) {
            if ($x->name === 'background') {
                $l = $x;
                break;
            }
        }
        if (!$l) {
            $l = $this->layer('background', ['order' => -1000]);
        }
        $l->el->children = [];
        $l->rect(0, 0, $this->width, $this->height, ['fill' => $fill]);

        return $this;
    }

    /**
     * Create a named layer (a <g>). Layers are stacked by `order`
     * (default: creation order after main).
     *
     * @param array<string,mixed> $o
     */
    public function layer(string $name, array $o = []): Layer
    {
        $order = $o['order'] ?? null;
        unset($o['order']);
        $g = new El('g', array_merge(['data-layer' => $name], self::attrs($o)));
        $this->root->children[] = $g;
        $l = new Layer($this->doc, $this, $g, [$this->root, $g], $name, $order ?? count($this->layers));
        $this->layers[] = $l;

        return $l;
    }

    public function getLayer(string $name): ?Layer
    {
        foreach ($this->layers as $l) {
            if ($l->name === $name) {
                return $l;
            }
        }

        return null;
    }

    /** Root element with layers sorted by order (stable). */
    public function tree(): El
    {
        if ($this->imported) {
            return $this->root;
        }
        $t = new El('svg', $this->root->attrs);
        $nonLayers = array_values(array_filter(
            $this->root->children,
            fn ($c) => !($c instanceof El && isset($c->attrs['data-layer']))
        ));
        $sorted = $this->layers;
        $idx = array_keys($sorted);
        array_multisort(
            array_map(fn ($l) => $l->order, $sorted), SORT_ASC, SORT_NUMERIC,
            $idx, SORT_ASC, SORT_NUMERIC,
            $sorted
        );
        $t->children = [...$nonLayers, ...array_map(fn ($l) => $l->el, $sorted)];

        return $t;
    }
}
