<?php

declare(strict_types=1);

namespace Folio;

use Folio\Util\Fmt;

/**
 * Document options: toggleable auto-pagination, overflow behaviour,
 * data validation and missing-font handling — plus the named presets
 * that select a coherent combination of them.
 *
 * Identical names/values in all three Folio packages (folio-studio-js,
 * folio-studio-builder, folio-studio-php); keep them in sync.
 *
 *   pagination:  'auto' | 'off'              default 'auto'
 *     'auto': content overflowing a page continues onto a new page
 *             (text blocks split across pages; tables paginate).
 *     'off':  no automatic pagination; overflow is governed by onOverflow.
 *   onOverflow:  'error' | 'warn' | 'clip'
 *     What happens when content exceeds a page and pagination is off
 *     (or a single unbreakable element exceeds a page even with
 *     pagination on). 'error' throws a named error; 'warn' renders what
 *     fits, warns, and marks the document overflowed; 'clip' clips
 *     silently (the old behaviour, now explicit and only when chosen).
 *   validation:  'strict' | 'lenient'        default 'strict'
 *     'strict': throw named errors on null/NaN data, missing required
 *     fields, bad grade codes and wrong types. 'lenient': coerce
 *     null to '', NaN to '' with a warning, and continue.
 *   missingFont: 'error' | 'warn'
 *     'error' throws when the requested family/weight/style is not
 *     registered; 'warn' falls back to a registered font and warns.
 *
 * Presets (a `preset` option selects one; any explicitly passed option
 * overrides the preset):
 *   strict      { validation: 'strict',   pagination: 'auto', onOverflow: 'error', missingFont: 'error' }
 *   lenient     { validation: 'lenient',  pagination: 'auto', onOverflow: 'warn',  missingFont: 'warn'  }
 *   single-page { validation: 'strict',   pagination: 'off',  onOverflow: 'error', missingFont: 'error' }
 *   draft       { validation: 'lenient',  pagination: 'off',  onOverflow: 'clip',  missingFont: 'warn'  }
 *
 * The production default (no preset given) is the `strict` preset.
 * Behaviour changes are gated behind these options: code that passes no
 * options gets the strict defaults, which only fire on genuinely bad
 * input (NaN data, missing required element fields, an unregistered
 * font family with no fallback, content that does not fit) — well-formed
 * documents render exactly as before.
 */
final class DocOptions
{
    public const PRESETS = [
        'strict' => ['validation' => 'strict', 'pagination' => 'auto', 'onOverflow' => 'error', 'missingFont' => 'error'],
        'lenient' => ['validation' => 'lenient', 'pagination' => 'auto', 'onOverflow' => 'warn', 'missingFont' => 'warn'],
        'single-page' => ['validation' => 'strict', 'pagination' => 'off', 'onOverflow' => 'error', 'missingFont' => 'error'],
        'draft' => ['validation' => 'lenient', 'pagination' => 'off', 'onOverflow' => 'clip', 'missingFont' => 'warn'],
    ];

    public const DEFAULT_PRESET = 'strict';

    /** @param array<string,mixed> $o @return array{preset:string,validation:string,pagination:string,onOverflow:string,missingFont:string} */
    public static function resolve(array $o = []): array
    {
        $preset = $o['preset'] ?? self::DEFAULT_PRESET;
        if (!is_string($preset) || !isset(self::PRESETS[$preset])) {
            throw new \RuntimeException('Folio option error: unknown preset "' . Fmt::jsString($preset) . '". Known: ' . implode(', ', array_keys(self::PRESETS)));
        }
        $base = self::PRESETS[$preset];
        $out = ['preset' => $preset];
        foreach (['validation', 'pagination', 'onOverflow', 'missingFont'] as $k) {
            $out[$k] = $o[$k] ?? $base[$k];
        }
        self::assertEnum('validation', $out['validation'], ['strict', 'lenient']);
        self::assertEnum('pagination', $out['pagination'], ['auto', 'off']);
        self::assertEnum('onOverflow', $out['onOverflow'], ['error', 'warn', 'clip']);
        self::assertEnum('missingFont', $out['missingFont'], ['error', 'warn']);

        return $out;
    }

    /** @param string[] $allowed */
    private static function assertEnum(string $key, mixed $v, array $allowed): void
    {
        if (!in_array($v, $allowed, true)) {
            throw new \RuntimeException('Folio option error: ' . $key . ' must be one of ' . implode(', ', $allowed) . ', got "' . Fmt::jsString($v) . '"');
        }
    }

    /**
     * Scan template/spec data for values strict validation rejects.
     * NaN / infinite floats throw in strict mode; in lenient mode they are
     * replaced with '' and a warning is recorded. Nulls are left alone —
     * they mark optional fields (logo, signature, …), not bad data.
     *
     * @param string[] $warnings appended to (lenient mode only)
     */
    public static function scanData(mixed $data, string $validation, array &$warnings, string $path = ''): mixed
    {
        if (is_float($data) && (is_nan($data) || is_infinite($data))) {
            if ($validation === 'strict') {
                throw new \RuntimeException('Folio validation error: data' . ($path !== '' ? ' at "' . $path . '"' : '') . ' is ' . (is_nan($data) ? 'NaN' : 'infinite') . ', not a number');
            }
            $warnings[] = 'Folio validation warning: data' . ($path !== '' ? ' at "' . $path . '"' : '') . ' is ' . (is_nan($data) ? 'NaN' : 'infinite') . '; coerced to \'\'';

            return '';
        }
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $data[$k] = self::scanData($v, $validation, $warnings, $path === '' ? (string) $k : $path . '.' . $k);
            }
        }

        return $data;
    }

    /**
     * Coerce one data value the lenient way (null/NaN -> '' with a warning).
     * Strict mode throws instead. Used for bound placeholder values.
     *
     * @param string[] $warnings appended to (lenient mode only)
     */
    public static function coerceValue(mixed $v, string $validation, array &$warnings, string $what = 'value'): mixed
    {
        if ($v === null) {
            if ($validation === 'strict') {
                throw new \RuntimeException('Folio validation error: ' . $what . ' is null');
            }
            $warnings[] = 'Folio validation warning: ' . $what . ' is null; coerced to \'\'';

            return '';
        }
        if (is_float($v) && (is_nan($v) || is_infinite($v))) {
            if ($validation === 'strict') {
                throw new \RuntimeException('Folio validation error: ' . $what . ' is ' . (is_nan($v) ? 'NaN' : 'infinite') . ', not a number');
            }
            $warnings[] = 'Folio validation warning: ' . $what . ' is ' . (is_nan($v) ? 'NaN' : 'infinite') . '; coerced to \'\'';

            return '';
        }

        return $v;
    }

    /**
     * Apply the onOverflow policy for content that does not fit a page.
     * 'error' throws; 'warn' records the warning and marks the document
     * overflowed (via $markOverflowed); 'clip' does nothing.
     *
     * @param string[] $warnings appended to ('warn' only)
     */
    public static function handleOverflow(string $onOverflow, string $message, array &$warnings, ?callable $markOverflowed = null): void
    {
        if ($onOverflow === 'error') {
            throw new \RuntimeException('Folio overflow: ' . $message);
        }
        if ($onOverflow === 'warn') {
            $warnings[] = 'Folio overflow warning: ' . $message;
            if ($markOverflowed !== null) {
                $markOverflowed();
            }
        }
        // 'clip': clip silently, as before.
    }
}
