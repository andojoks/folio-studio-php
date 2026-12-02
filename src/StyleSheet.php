<?php

declare(strict_types=1);

namespace Folio;

/**
 * A parsed set of <style> rules (simple selectors: tag, .class, #id, tag.class, *).
 * Port of StyleSheet in folio/src/style.js.
 */
class StyleSheet
{
    /** @var array<int,array{tag:?string,cls:?string,id:?string,spec:int,order:int,decls:array<string,string>}> */
    public array $rules = [];

    public function __construct(?El $root = null)
    {
        if ($root) {
            $this->collect($root);
        }
    }

    public function collect(El|string $el): void
    {
        if (is_string($el)) {
            return;
        }
        if ($el->tag === 'style') {
            $this->addCSS($el->text());
        }
        foreach ($el->children as $c) {
            $this->collect($c);
        }
    }

    public function addCSS(string $css): void
    {
        $css = preg_replace('/\/\*[\s\S]*?\*\//', '', $css) ?? '';
        if (!preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $mm, PREG_SET_ORDER)) {
            return;
        }
        $order = count($this->rules);
        foreach ($mm as $m) {
            $decls = Style::parseDecls($m[2]);
            foreach (explode(',', $m[1]) as $sel) {
                $s = trim($sel);
                if ($s === '') {
                    continue;
                }
                if (!preg_match('/^([a-zA-Z][\w:-]*|\*)?(?:\.([\w-]+))?(?:#([\w-]+))?$/', $s, $p)) {
                    continue; // unsupported selector (combinators etc.)
                }
                // Guard against empty/partial matches consuming nothing.
                if (($p[0] ?? '') !== $s) {
                    continue;
                }
                $tag = ($p[1] ?? '') !== '' && $p[1] !== '*' ? $p[1] : null;
                $cls = ($p[2] ?? '') !== '' ? $p[2] : null;
                $id = ($p[3] ?? '') !== '' ? $p[3] : null;
                $this->rules[] = [
                    'tag' => $tag, 'cls' => $cls, 'id' => $id,
                    'spec' => ($id ? 100 : 0) + ($cls ? 10 : 0) + ($tag ? 1 : 0),
                    'order' => $order++, 'decls' => $decls,
                ];
            }
        }
        usort($this->rules, fn ($a, $b) => $a['spec'] <=> $b['spec'] ?: $a['order'] <=> $b['order']);
    }

    /** @return array<string,string>|null */
    public function match(El $el): ?array
    {
        if (count($this->rules) === 0) {
            return null;
        }
        $classes = preg_split('/\s+/', $el->attrs['class'] ?? '') ?: [];
        $out = [];
        $hit = false;
        foreach ($this->rules as $r) {
            if ($r['tag'] !== null && $r['tag'] !== $el->tag) {
                continue;
            }
            if ($r['cls'] !== null && !in_array($r['cls'], $classes, true)) {
                continue;
            }
            if ($r['id'] !== null && $r['id'] !== ($el->attrs['id'] ?? null)) {
                continue;
            }
            foreach ($r['decls'] as $k => $v) {
                $out[$k] = $v;
            }
            $hit = true;
        }

        return $hit ? $out : null;
    }
}
