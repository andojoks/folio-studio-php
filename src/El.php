<?php

declare(strict_types=1);

namespace Folio;

/**
 * A tiny SVG/XML DOM: element class, parser and serializer.
 * Port of folio/src/dom.js.
 */
class El
{
    /** @var array<string,string> */
    public array $attrs = [];

    /** @var array<El|string> */
    public array $children = [];

    /** Layout info attached by TreeResolver (bbox/width/height/lines). */
    public ?array $layout = null;

    /**
     * @param array<string,string> $attrs
     * @param array<El|string> $children
     */
    public function __construct(public string $tag, array $attrs = [], array $children = [])
    {
        $this->attrs = $attrs;
        $this->children = $children;
    }

    public function get(string $name, mixed $def = null): mixed
    {
        return $this->attrs[$name] ?? $def;
    }

    public function set(string $name, mixed $value): static
    {
        if ($value === null) {
            unset($this->attrs[$name]);
        } else {
            $this->attrs[$name] = (string) $value;
        }

        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->attrs[$name]);
    }

    public function append(El|string|null ...$nodes): static
    {
        foreach ($nodes as $n) {
            if ($n !== null) {
                $this->children[] = $n;
            }
        }

        return $this;
    }

    /** @return El[] */
    public function els(): array
    {
        return array_values(array_filter($this->children, fn ($c) => $c instanceof El));
    }

    public function text(): string
    {
        $out = '';
        foreach ($this->children as $c) {
            $out .= $c instanceof El ? $c->text() : $c;
        }

        return $out;
    }

    public function clone(bool $deep = true): static
    {
        $kids = [];
        if ($deep) {
            foreach ($this->children as $c) {
                $kids[] = $c instanceof El ? $c->clone(true) : $c;
            }
        }

        return new static($this->tag, $this->attrs, $kids);
    }

    /** Depth-first search for an element by id. */
    public function find(string $id): ?El
    {
        if (($this->attrs['id'] ?? null) === $id) {
            return $this;
        }
        foreach ($this->children as $c) {
            if ($c instanceof El) {
                $r = $c->find($id);
                if ($r) {
                    return $r;
                }
            }
        }

        return null;
    }

    public function toString(array $opts = []): string
    {
        return self::serialize($this, $opts);
    }

    public function __toString(): string
    {
        return self::serialize($this);
    }

    // ---- entities ----------------------------------------------------------------------------

    private const ENT = [
        'amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'",
        'nbsp' => "\u{00A0}", 'copy' => "\u{00A9}", 'reg' => "\u{00AE}",
        'ndash' => "\u{2013}", 'mdash' => "\u{2014}", 'hellip' => "\u{2026}",
        'bull' => "\u{2022}", 'middot' => "\u{00B7}",
    ];

    public static function decode(string $s): string
    {
        if (!str_contains($s, '&')) {
            return $s;
        }

        return preg_replace_callback(
            '/&(#x[0-9a-fA-F]+|#\d+|[a-zA-Z]+);/',
            function ($m) {
                $e = $m[1];
                if ($e[0] === '#') {
                    $cp = ($e[1] === 'x' || $e[1] === 'X')
                        ? hexdec(substr($e, 2))
                        : (int) substr($e, 1);
                    if ($cp < 0 || $cp > 0x10FFFF) {
                        return $m[0];
                    }

                    return Util\Chars::chr($cp);
                }

                return self::ENT[$e] ?? $m[0];
            },
            $s
        ) ?? $s;
    }

    public static function escapeText(mixed $s): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $s);
    }

    public static function escapeAttr(mixed $s): string
    {
        return str_replace('"', '&quot;', self::escapeText($s));
    }

    // ---- parser ------------------------------------------------------------------------------

    /** Parse an XML/SVG string. Returns the root element. */
    public static function parse(string $src): El
    {
        $root = new El('#document');
        $stack = [];
        $cur = $root;
        $i = 0;
        $n = strlen($src);
        while ($i < $n) {
            if ($src[$i] !== '<') {
                $j = strpos($src, '<', $i);
                if ($j === false) {
                    $j = $n;
                }
                $cur->children[] = self::decode(substr($src, $i, $j - $i));
                $i = $j;
            } elseif (str_starts_with(substr($src, $i, 4), '<!--')) {
                $j = strpos($src, '-->', $i);
                $i = $j === false ? $n : $j + 3;
            } elseif (str_starts_with(substr($src, $i, 9), '<![CDATA[')) {
                $j = strpos($src, ']]>', $i);
                if ($j === false) {
                    throw new \RuntimeException('XML: unterminated CDATA section');
                }
                $cur->children[] = substr($src, $i + 9, $j - ($i + 9));
                $i = $j + 3;
            } elseif (str_starts_with(substr($src, $i, 2), '<?')) {
                $j = strpos($src, '?>', $i);
                $i = $j === false ? $n : $j + 2;
            } elseif ($i + 1 < $n && $src[$i + 1] === '!') {
                $depth = 0;
                $j = $i;
                for (; $j < $n; $j++) {
                    if ($src[$j] === '[') {
                        $depth++;
                    } elseif ($src[$j] === ']') {
                        $depth--;
                    } elseif ($src[$j] === '>' && $depth <= 0) {
                        break;
                    }
                }
                $i = $j + 1;
            } elseif ($i + 1 < $n && $src[$i + 1] === '/') {
                $j = strpos($src, '>', $i);
                if (empty($stack)) {
                    throw new \RuntimeException('XML: unexpected closing tag at ' . $i);
                }
                $cur = array_pop($stack);
                $i = ($j === false ? $n - 1 : $j) + 1;
            } else {
                // Opening tag: <name attrs...>
                if (!preg_match('/\G<([^\s\/>]+)/', $src, $m, 0, $i)) {
                    throw new \RuntimeException('XML: bad tag at ' . $i);
                }
                $name = $m[1];
                $p = $i + strlen($m[0]);
                $attrs = [];
                for (;;) {
                    while ($p < $n && ctype_space($src[$p])) {
                        $p++;
                    }
                    if ($p >= $n || $src[$p] === '>' || $src[$p] === '/') {
                        break;
                    }
                    // attr name
                    $ns = $p;
                    while ($p < $n && !ctype_space($src[$p]) && $src[$p] !== '=' && $src[$p] !== '/' && $src[$p] !== '>') {
                        $p++;
                    }
                    $aname = substr($src, $ns, $p - $ns);
                    if ($aname === '') {
                        throw new \RuntimeException('XML: bad attribute near ' . substr($src, $p, 30));
                    }
                    while ($p < $n && ctype_space($src[$p])) {
                        $p++;
                    }
                    $aval = '';
                    if ($p < $n && $src[$p] === '=') {
                        $p++;
                        while ($p < $n && ctype_space($src[$p])) {
                            $p++;
                        }
                        if ($p < $n && ($src[$p] === '"' || $src[$p] === "'")) {
                            $q = $src[$p];
                            $p++;
                            $vs = $p;
                            $ve = strpos($src, $q, $p);
                            if ($ve === false) {
                                throw new \RuntimeException('XML: unterminated attribute value near ' . substr($src, $vs, 30));
                            }
                            $aval = substr($src, $vs, $ve - $vs);
                            $p = $ve + 1;
                        } else {
                            // Bare value (lenient): read until whitespace or >.
                            $vs = $p;
                            while ($p < $n && !ctype_space($src[$p]) && $src[$p] !== '>') {
                                if ($src[$p] === '/' && ($p + 1 < $n && $src[$p + 1] === '>')) {
                                    break;
                                }
                                $p++;
                            }
                            $aval = substr($src, $vs, $p - $vs);
                        }
                    }
                    $attrs[$aname] = self::decode($aval);
                }
                $el = new El($name, $attrs);
                $cur->children[] = $el;
                if ($p < $n && $src[$p] === '/') {
                    $e = strpos($src, '>', $p);
                    $p = ($e === false ? $n - 1 : $e) + 1;
                } else {
                    $stack[] = $cur;
                    $cur = $el;
                    $p++;
                }
                $i = $p;
            }
        }
        foreach ($root->children as $c) {
            if ($c instanceof El) {
                return $c;
            }
        }
        throw new \RuntimeException('XML: no root element');
    }

    // ---- serializer --------------------------------------------------------------------------

    /**
     * Serialize an element tree to a string.
     *
     * @param El|string $el
     */
    public static function serialize(El|string $el, array $opts = [], int $depth = 0): string
    {
        if (is_string($el)) {
            return self::escapeText($el);
        }
        $indent = $opts['indent'] ?? '';
        if ($el->tag === 'text') {
            $indent = ''; // never alter text whitespace
        }
        $pad = $indent !== '' ? "\n" . str_repeat($indent, $depth) : '';
        $s = '<' . $el->tag;
        foreach ($el->attrs as $k => $v) {
            $s .= ' ' . $k . '="' . self::escapeAttr($v) . '"';
        }
        if (count($el->children) === 0) {
            return $s . '/>';
        }
        $s .= '>';
        $textOnly = true;
        foreach ($el->children as $c) {
            if ($c instanceof El) {
                $textOnly = false;
                break;
            }
        }
        if ($el->tag === 'style' || $el->tag === 'script') {
            return $s . implode('', array_map(fn ($c) => $c instanceof El ? self::serialize($c) : $c, $el->children)) . '</' . $el->tag . '>';
        }
        foreach ($el->children as $c) {
            $s .= ($textOnly || is_string($c) ? '' : $pad . $indent) . self::serialize($c, ['indent' => $indent], $depth + 1);
        }

        return $s . ($textOnly ? '' : $pad) . '</' . $el->tag . '>';
    }
}
