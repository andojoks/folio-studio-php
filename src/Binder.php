<?php

declare(strict_types=1);

namespace Folio;

/**
 * Minimal {{mustache}}-style data binding for SVG templates.
 *   {{path.to.value}}  {{value | upper}}  {{{raw}}}
 *   {{#each list}}..{{@index}}..{{this}}..{{/each}}  {{#if x}}..{{else}}..{{/if}}
 * Port of folio/src/bind.js.
 */
final class Binder
{
    /** @var array<string,callable> */
    private static array $filters = [];

    private static function filters(): array
    {
        if (self::$filters === []) {
            self::$filters = [
                'upper' => fn ($v) => mb_strtoupper((string) $v, 'UTF-8'),
                'lower' => fn ($v) => mb_strtolower((string) $v, 'UTF-8'),
                'title' => fn ($v) => preg_replace_callback('/\b\w/', fn ($m) => strtoupper($m[0]), (string) $v),
                'fixed' => fn ($v, $n = 2) => Util\Fmt::toFixed((float) $v, (int) $n),
                'number' => fn ($v) => self::formatNumber((float) $v),
                'currency' => fn ($v, $c = 'USD') => self::formatCurrency((float) $v, (string) $c),
                'date' => fn ($v) => self::formatDate($v),
            ];
        }

        return self::$filters;
    }

    /**
     * Register (or override) a `{{x | name}}` filter.
     */
    public static function addFilter(string $name, callable $fn): void
    {
        self::filters();
        self::$filters[$name] = $fn;
    }

    /**
     * Apply a named filter (unknown names leave the value untouched).
     *
     * @param string[] $args
     */
    public static function applyFilter(string $name, mixed $v, array $args = []): mixed
    {
        $filters = self::filters();
        if (!isset($filters[$name])) {
            return $v;
        }

        return ($filters[$name])($v ?? '', ...$args);
    }

    /**
     * Mirror of JS Number(v).toLocaleString('en-US') (max 3 fraction digits).
     */
    public static function formatNumber(float $v): string
    {
        if (is_nan($v)) {
            return 'NaN';
        }
        if (is_infinite($v)) {
            return $v > 0 ? '∞' : '-∞';
        }
        // Round first (JS rounds the value, then groups), trim, then group.
        // Note: toLocaleString keeps the sign of -0 (unlike toFixed).
        $negZero = $v == 0.0 && Util\Fmt::isNegativeZero($v);
        $s = Util\Fmt::toFixed($v, 3);
        if (str_contains($s, 'e') || str_contains($s, 'E')) {
            // >= 1e21: doubles are integers; expand fully like toLocaleString.
            $neg = $v < 0;
            $s = sprintf('%.0f', abs($v));
            $grouped = '';
            $len = strlen($s);
            for ($i = 0; $i < $len; $i++) {
                if ($i > 0 && ($len - $i) % 3 === 0) {
                    $grouped .= ',';
                }
                $grouped .= $s[$i];
            }

            return ($neg ? '-' : '') . $grouped;
        }
        $neg = $negZero || str_starts_with($s, '-');
        if (str_starts_with($s, '-')) {
            $s = substr($s, 1);
        }
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        $dot = strpos($s, '.');
        $int = $dot === false ? $s : substr($s, 0, $dot);
        $frac = $dot === false ? '' : substr($s, $dot);
        $grouped = '';
        $len = strlen($int);
        for ($i = 0; $i < $len; $i++) {
            if ($i > 0 && ($len - $i) % 3 === 0) {
                $grouped .= ',';
            }
            $grouped .= $int[$i];
        }

        return ($neg ? '-' : '') . $grouped . $frac;
    }

    /**
     * Mirror of JS Number(v).toLocaleString('en-US', {style:'currency', currency}).
     */
    public static function formatCurrency(float $v, string $currency = 'USD'): string
    {
        $symbols = [
            'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'CNY' => '¥',
            'CHF' => 'CHF ', 'CAD' => 'CA$', 'AUD' => 'A$', 'XAF' => 'FCFA ',
            'XOF' => 'CFA ', 'NGN' => '₦', 'GHS' => '₵', 'KES' => 'Ksh ',
            'ZAR' => 'R ', 'INR' => '₹',
        ];
        $zero = ['JPY'];
        $dec = in_array(strtoupper($currency), $zero, true) ? 0 : 2;
        $sym = $symbols[strtoupper($currency)] ?? (strtoupper($currency) . ' ');
        if (is_nan($v)) {
            return $sym . 'NaN';
        }
        if (is_infinite($v)) {
            return ($v < 0 ? '-' : '') . $sym . '∞';
        }
        $s = Util\Fmt::toFixed($v, $dec);
        $neg = str_starts_with($s, '-') || ($v == 0.0 && Util\Fmt::isNegativeZero($v));
        $s = ltrim($s, '-');
        $dot = strpos($s, '.');
        $int = $dot === false ? $s : substr($s, 0, $dot);
        $frac = $dot === false ? '' : substr($s, $dot);
        $grouped = '';
        $len = strlen($int);
        for ($i = 0; $i < $len; $i++) {
            if ($i > 0 && ($len - $i) % 3 === 0) {
                $grouped .= ',';
            }
            $grouped .= $int[$i];
        }

        return ($neg ? '-' : '') . $sym . $grouped . $frac;
    }

    /**
     * Mirror of JS new Date(v).toLocaleDateString('en-US', {year,month,day}).
     */
    public static function formatDate(mixed $v): string
    {
        // Mirror JS `new Date(v)` semantics: numbers are milliseconds,
        // date-only strings follow the JS (US-centric) parsing quirks.
        try {
            if ($v instanceof \DateTimeInterface) {
                return $v->format('F j, Y');
            }
            if (is_int($v) || is_float($v)) {
                if (is_nan((float) $v) || is_infinite((float) $v)) {
                    return 'Invalid Date';
                }
                $d = (new \DateTimeImmutable('@' . (int) floor(((float) $v) / 1000)))
                    ->setTimezone(new \DateTimeZone(date_default_timezone_get()));

                return $d->format('F j, Y');
            }
            $s = trim((string) $v);
            if (preg_match('/^\d{4}$/', $s)) {
                $s = $s . '-01-01'; // new Date("2026") -> Jan 1
            } elseif (preg_match('/^\d{5,}$/', $s)) {
                return 'Invalid Date'; // new Date("1698796800000") is invalid
            } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/', $s, $m) && (int) $m[1] > 12) {
                return 'Invalid Date'; // JS has no dd/mm/yyyy fallback
            }
            $d = new \DateTimeImmutable($s);

            return $d->format('F j, Y');
        } catch (\Throwable) {
            return 'Invalid Date';
        }
    }

    // ---- lookup / eval -------------------------------------------------------------------------

    private static function lookup(string $path, array $scopes): mixed
    {
        $path = trim($path);
        if ($path === 'this') {
            $top = $scopes[count($scopes) - 1];

            return is_array($top) ? ($top['this'] ?? null) : null;
        }
        // Split into segments: dotted keys and [index] parts, so array paths
        // such as signatories[0].name and companyLines[0] resolve (a plain
        // split('.') leaves 'signatories[0]' as one key, which never exists).
        // Mirrors the JS engine's lookup() in src/bind.js.
        preg_match_all('/([^.[\]]+)|\[(\d+)\]/', $path, $m, PREG_SET_ORDER);
        $keys = array_map(fn ($mm) => (($mm[1] ?? '') !== '') ? $mm[1] : ($mm[2] ?? ''), $m);
        for ($i = count($scopes) - 1; $i >= 0; $i--) {
            $cur = $scopes[$i];
            $ok = true;
            foreach ($keys as $k) {
                if ($k === '') {
                    $ok = false;
                    break;
                }
                if (is_array($cur) && array_key_exists($k, $cur)) {
                    $cur = $cur[$k];
                } elseif (is_object($cur) && (isset($cur->$k) || property_exists($cur, $k))) {
                    $cur = $cur->$k;
                } else {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return $cur;
            }
        }

        return null;
    }

    private static function evalExpr(string $expr, array $scopes): mixed
    {
        $parts = array_map('trim', explode('|', $expr));
        $p = array_shift($parts);
        $v = self::lookup($p, $scopes);
        foreach ($parts as $f) {
            if ($f === '') {
                continue;
            }
            $bits = preg_split('/\s+/', $f) ?: [];
            $name = array_shift($bits);
            $filters = self::filters();
            if (isset($filters[$name])) {
                $v = ($filters[$name])($v ?? '', ...$bits);
            }
        }

        return $v;
    }

    /** Mirror of JavaScript truthiness (note: [] and '0' are truthy in JS). */
    private static function jsTruthy(mixed $v): bool
    {
        if ($v === null || $v === false) {
            return false;
        }
        if (is_int($v) || is_float($v)) {
            return $v != 0 && !is_nan((float) $v);
        }
        if (is_string($v)) {
            return $v !== '';
        }

        return true;
    }

    // ---- parse / render ------------------------------------------------------------------------

    private static function parse(string $src): array
    {
        preg_match_all('/\{\{\{([\s\S]+?)\}\}\}|\{\{([\s\S]+?)\}\}/', $src, $mm, PREG_OFFSET_CAPTURE);
        $last = 0;
        $stackRefs = [];
        $nodes = ['kids' => []];
        $stackRefs[] = &$nodes;
        foreach ($mm[0] as $mi => $full) {
            $text = $full[0];
            $pos = $full[1];
            if ($pos > $last) {
                $stackRefs[count($stackRefs) - 1]['kids'][] = substr($src, $last, $pos - $last);
            }
            $last = $pos + strlen($text);
            $raw = $mm[1][$mi][0];
            $hasRaw = $mm[1][$mi][1] !== -1;
            if ($hasRaw) {
                $stackRefs[count($stackRefs) - 1]['kids'][] = ['raw' => $raw];
                continue;
            }
            $t = trim($mm[2][$mi][0]);
            if ($t !== '' && $t[0] === '#') {
                $bits = preg_split('/\s+/', substr($t, 1)) ?: [];
                $kind = array_shift($bits);
                $node = ['kind' => $kind, 'expr' => implode(' ', $bits), 'kids' => [], 'else' => null, 'inElse' => false];
                $stackRefs[count($stackRefs) - 1]['kids'][] = $node;
                $topIdx = count($stackRefs) - 1;
                $kidIdx = count($stackRefs[$topIdx]['kids']) - 1;
                $stackRefs[] = &$stackRefs[$topIdx]['kids'][$kidIdx];
            } elseif ($t === 'else') {
                $top = &$stackRefs[count($stackRefs) - 1];
                $top['else'] = [];
                $top['inElse'] = true;
                $top['kidsMain'] = $top['kids'];
                $top['kids'] = [];
                // Point subsequent pushes at else: swap kids storage.
                $top['kids'] = &$top['else'];
                unset($top);
            } elseif ($t !== '' && $t[0] === '/') {
                if (count($stackRefs) <= 1) {
                    continue; // stray closing tag: ignore
                }
                $top = &$stackRefs[count($stackRefs) - 1];
                if (!empty($top['inElse'])) {
                    // 'kids' is currently a reference to 'else': break it first
                    // or the assignment below would overwrite the else-branch.
                    unset($top['kids']);
                    $top['kids'] = $top['kidsMain'];
                    unset($top['kidsMain']);
                }
                unset($top);
                array_pop($stackRefs);
            } else {
                $stackRefs[count($stackRefs) - 1]['kids'][] = ['expr' => $t];
            }
        }
        if ($last < strlen($src)) {
            $stackRefs[count($stackRefs) - 1]['kids'][] = substr($src, $last);
        }

        return $nodes['kids'];
    }

    /** @param array<int,mixed> $nodes */
    private static function render(array $nodes, array $scopes, bool $strict = false): string
    {
        $out = '';
        foreach ($nodes as $n) {
            if (is_string($n)) {
                $out .= $n;
            } elseif (isset($n['raw'])) {
                $v = self::evalExpr($n['raw'], $scopes);
                if ($strict && $v === null) {
                    throw new \RuntimeException('Folio validation error: missing data for placeholder {{{' . $n['raw'] . '}}}');
                }
                $out .= $v ?? '';
            } elseif (($n['kind'] ?? null) === 'each') {
                $list = self::evalExpr($n['expr'], $scopes) ?? [];
                if ($list instanceof \Traversable) {
                    $list = iterator_to_array($list);
                } elseif (!is_array($list)) {
                    $list = [$list];
                } elseif (!array_is_list($list)) {
                    $list = array_values($list);
                }
                $i = 0;
                foreach ($list as $item) {
                    $extra = (is_array($item) && array_is_list($item) === false) ? $item : [];
                    if (is_object($item)) {
                        $extra = get_object_vars($item);
                    }
                    $out .= self::render($n['kids'], [...$scopes, array_merge($extra, ['this' => $item, '@index' => $i, '@number' => $i + 1])], $strict);
                    $i++;
                }
            } elseif (($n['kind'] ?? null) === 'if') {
                $v = self::evalExpr($n['expr'], $scopes);
                $show = self::jsTruthy($v) && !(is_array($v) && count($v) === 0);
                $out .= self::render($show ? $n['kids'] : ($n['else'] ?? []), $scopes, $strict);
            } elseif (isset($n['expr'])) {
                if (str_starts_with($n['expr'], '@')) {
                    $out .= self::lookup($n['expr'], $scopes) ?? '';
                } else {
                    $v = self::evalExpr($n['expr'], $scopes);
                    if ($strict && $v === null) {
                        throw new \RuntimeException('Folio validation error: missing data for placeholder {{' . $n['expr'] . '}}');
                    }
                    $out .= El::escapeText($v ?? '');
                }
            }
        }

        return $out;
    }

    /**
     * Bind data into a template string.
     *
     * @param array<string,mixed>|object $data
     * @param array{strict?:bool} $o Pass ['strict' => true] (or use a Folio
     *   with validation 'strict') to throw on a placeholder whose data is
     *   missing instead of rendering it empty.
     */
    public static function bind(string $src, array|object $data, array $o = []): string
    {
        if (is_object($data)) {
            $data = get_object_vars($data);
        }

        return self::render(self::parse($src), [$data], !empty($o['strict']));
    }

    /**
     * Alias of {@see bind()} matching the JS engine's export name.
     *
     * @param array<string,mixed>|object $data
     * @param array{strict?:bool} $o
     */
    public static function bindTemplate(string $src, array|object $data, array $o = []): string
    {
        return self::bind($src, $data, $o);
    }
}
