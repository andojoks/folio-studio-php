<?php

declare(strict_types=1);

// Zero-dependency autoloader for the Folio package + its tests.
// (When installed via Composer, vendor/autoload.php is used instead and this
// file is only a fallback for the standalone test runner.)

$folioSrc = dirname(__DIR__) . '/src';
$folioTests = __DIR__;

spl_autoload_register(function (string $class) use ($folioSrc, $folioTests) {
    if (str_starts_with($class, 'Folio\\Tests\\')) {
        $rel = substr($class, strlen('Folio\\Tests\\'));
        $file = $folioTests . '/' . str_replace('\\', '/', $rel) . '.php';
        if (is_file($file)) {
            require $file;
        }

        return;
    }
    if (str_starts_with($class, 'Folio\\')) {
        $rel = substr($class, strlen('Folio\\'));
        $file = $folioSrc . '/' . str_replace('\\', '/', $rel) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
