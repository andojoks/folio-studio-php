<?php

declare(strict_types=1);

namespace Folio\Laravel\View\Components;

use Folio\Folio;
use Folio\Util\Fmt;
use Illuminate\View\Component;

/**
 * <x-folio-page size="A4" orientation="portrait" background="#ffffff">
 *   ...SVG content (Blade {{ }} available)...
 * </x-folio-page>
 *
 * Renders the <svg> root for one PDF page. Page size resolves exactly like
 * Folio::addPage() (sizes key, [w, h] pair or ['width'=>..,'height'=>..]).
 */
class Page extends Component
{
    public function __construct(
        public string|array $size = 'A4',
        public string $orientation = 'portrait',
        public ?string $background = null,
    ) {
    }

    /** Inline Blade view (compiled by Laravel, so {!! $slot !!} stays raw SVG). */
    public function render(): string
    {
        // Throwaway page: reuse Folio's own size/orientation resolution + errors.
        $probe = (new Folio())->addPage(['size' => $this->size, 'orientation' => $this->orientation]);
        $w = Fmt::str($probe->width);
        $h = Fmt::str($probe->height);
        $bg = $this->background !== null && $this->background !== ''
            ? '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="' . htmlspecialchars($this->background, ENT_QUOTES) . '"/>'
            : '';

        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">' . $bg . '{!! $slot !!}</svg>';
    }
}
