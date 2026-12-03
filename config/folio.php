<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default page options
    |--------------------------------------------------------------------------
    | Merged into every document the factory builds. Per-call options always
    | win. `size` is a Folio::sizes() key (A4, Letter, ...) or [w, h] in px.
    */
    'size' => 'A4',
    'orientation' => 'portrait',
    'margin' => 48,

    /*
    |--------------------------------------------------------------------------
    | PDF metadata defaults
    |--------------------------------------------------------------------------
    */
    'title' => null,
    'author' => null,

    /*
    |--------------------------------------------------------------------------
    | Fonts
    |--------------------------------------------------------------------------
    | `defaultFonts`: load the bundled OFL fonts (Lora, Poppins, Playfair
    | Display, Cinzel, Great Vibes, Pinyon Script). Set `fonts` to false to
    | skip them, or map extra families: 'Brand' => ['regular' => path, ...]
    | (slots: regular, bold, italic, boldItalic, light, medium, semibold,
    | black) or 'Brand' => '/path/to/Brand-Regular.ttf' for a single file.
    */
    'defaultFonts' => true,
    'fonts' => [
        // 'Brand' => ['regular' => resource_path('fonts/Brand-Regular.ttf')],
    ],

    /*
    |--------------------------------------------------------------------------
    | Document options (see Folio\DocOptions)
    |--------------------------------------------------------------------------
    | `preset`: 'strict' (production default), 'lenient', 'single-page'
    | (certificates, ID cards — must fit one page) or 'draft'. Individual
    | options override the preset: `validation` ('strict' | 'lenient'),
    | `pagination` ('auto' | 'off'), `onOverflow` ('error' | 'warn' |
    | 'clip'), `missingFont` ('error' | 'warn').
    */
    // 'preset' => 'strict',

    /*
    |--------------------------------------------------------------------------
    | Generic family aliases
    |--------------------------------------------------------------------------
    | Map CSS generics to registered families, e.g. 'sans-serif' => 'Brand'.
    */
    'font_aliases' => [
        // 'sans-serif' => 'Brand',
    ],
];
