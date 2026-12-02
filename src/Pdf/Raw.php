<?php

declare(strict_types=1);

namespace Folio\Pdf;

/** Raw pre-serialized PDF fragment. */
final class Raw
{
    public function __construct(public string $s) {}
}
