<?php

declare(strict_types=1);

namespace Folio\Builder;

use Folio\El;
use Folio\Folio;

class Layer extends Canvas
{
    public string $name;
    public float|int $order;

    /** @param El[] $chain */
    public function __construct(Folio $doc, Page $page, El $el, array $chain, string $name, float|int $order)
    {
        parent::__construct($doc, $page, $el, $chain);
        $this->name = $name;
        $this->order = $order;
    }
}
