<?php

declare(strict_types=1);

namespace Folio\Pdf;

use Folio\Util\Bytes;
use Folio\Util\Zlib;

/**
 * Low-level PDF object model & serializer. Port of folio/src/pdf.js.
 */
class Doc
{
    /** @var array<int,mixed> */
    public array $objs = [];

    public function alloc(): Ref
    {
        $this->objs[] = null;

        return new Ref(count($this->objs));
    }

    public function set(Ref $ref, mixed $value): Ref
    {
        $this->objs[$ref->n - 1] = $value;

        return $ref;
    }

    public function add(mixed $value): Ref
    {
        return $this->set($this->alloc(), $value);
    }

    /** Serialize to bytes. */
    public function build(Ref $root, Ref $info, string $id): string
    {
        $parts = [];
        $offsets = [];
        $pos = 0;
        $push = function (string $x) use (&$parts, &$pos) {
            $parts[] = $x;
            $pos += strlen($x);
        };
        $push("%PDF-1.7\n%\xE2\xE3\xCF\xD3\n");
        foreach ($this->objs as $i => $o) {
            $offsets[] = $pos;
            $push(($i + 1) . " 0 obj\n");
            if ($o instanceof Stream) {
                $data = $o->data;
                $dict = $o->dict;
                if ($o->compress && !isset($dict['Filter'])) {
                    $z = Zlib::deflate($data);
                    if (strlen($z) < strlen($data)) {
                        $data = $z;
                        $dict['Filter'] = '/FlateDecode';
                    }
                }
                $dict['Length'] = strlen($data);
                $push(Format::serialize($dict) . "\nstream\n");
                $push($data);
                $push("\nendstream");
            } else {
                $push(Format::serialize($o));
            }
            $push("\nendobj\n");
        }
        $xref = $pos;
        $x = "xref\n0 " . (count($this->objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $x .= str_pad((string) $o, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
        }
        $push($x);
        $trailer = [
            'Size' => count($this->objs) + 1, 'Root' => $root, 'Info' => $info,
            'ID' => [new Raw('<' . $id . '>'), new Raw('<' . $id . '>')],
        ];
        $push('trailer' . "\n" . Format::serialize($trailer) . "\nstartxref\n" . $xref . "\n%%EOF\n");

        return Bytes::concat($parts);
    }
}
