<?php

declare(strict_types=1);

namespace Folio\Pdf;

/** Indirect object reference ("n 0 R"). */
final class Ref
{
    public function __construct(public int $n) {}
}
