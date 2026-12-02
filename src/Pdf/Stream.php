<?php

declare(strict_types=1);

namespace Folio\Pdf;

use Folio\Util\Bytes;

/** A PDF stream object. */
final class Stream
{
    /** @var array<string,mixed> */
    public array $dict;
    public string $data;
    public bool $compress;

    /** @param array<string,mixed> $dict */
    public function __construct(array $dict, string $data, bool $compress = true)
    {
        $this->dict = $dict;
        // Mirror JS: string data passes through latin1() (identity for ASCII).
        $this->data = Bytes::latin1($data);
        $this->compress = $compress;
    }
}
