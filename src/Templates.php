<?php

declare(strict_types=1);

namespace Folio;

/**
 * Template registry. Each template def is
 * { title, description?, sample?, docOptions?, render(doc, data, options) }.
 */
final class Templates
{
    /** @var array<string,array> */
    private static array $map = [];
    private static bool $booted = false;

    /** Register the bundled templates (keeps any user-registered overrides). */
    public static function ensureDefaults(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        self::$map += [
            'certificate' => Templates\Certificate::def(),
            'letter' => Templates\Letter::def(),
            'report-card' => Templates\ReportCard::def(),
            'transcript' => Templates\Transcript::def(),
            'invoice' => Templates\Invoice::def(),
            'id-card' => Templates\IdCard::def(),
        ];
    }

    /** @param array{title:string,description?:string,sample?:array,docOptions?:array,render:callable} $def */
    public static function register(string $name, array $def): void
    {
        self::$map[$name] = $def;
    }

    /** @return array<int,array{name:string,title:string,description:string}> */
    public static function list(): array
    {
        self::ensureDefaults();
        $out = [];
        foreach (self::$map as $name => $t) {
            $out[] = ['name' => $name, 'title' => $t['title'], 'description' => $t['description'] ?? ''];
        }

        return $out;
    }

    public static function get(string $name): array
    {
        self::ensureDefaults();
        if (!isset(self::$map[$name])) {
            throw new \RuntimeException('Unknown template "' . $name . '". Available: ' . implode(', ', array_keys(self::$map)));
        }

        return self::$map[$name];
    }

    public static function has(string $name): bool
    {
        self::ensureDefaults();

        return isset(self::$map[$name]);
    }
}
