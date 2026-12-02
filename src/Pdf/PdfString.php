<?php

declare(strict_types=1);

namespace Folio\Pdf;

/** A PDF text string (serialized as UTF-16BE hex). */
final class PdfString
{
    public function __construct(public string $s) {}
}
