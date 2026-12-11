<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */
/*
 * Test bootstrap. Uses Composer's autoloader when `composer install` was run; otherwise set ESPOCRM_DIR to an
 * EspoCRM installation to borrow its vendor directory (Guzzle) and use a minimal PSR-4 loader for this module.
 */

$composer = __DIR__ . '/../vendor/autoload.php';
$espo = getenv('ESPOCRM_DIR');

// An explicitly given EspoCRM installation wins; otherwise use Composer's dev dependencies.
if ($espo) {
    if (!file_exists($espo . '/vendor/autoload.php')) {
        fwrite(STDERR, "ESPOCRM_DIR has no vendor/autoload.php: $espo\n");
        exit(1);
    }

    require $espo . '/vendor/autoload.php';
} else if (file_exists($composer)) {
    require $composer;
} else {
    fwrite(STDERR, "Run `composer install`, or set ESPOCRM_DIR to an EspoCRM installation.\n");
    exit(1);
}

// Prepended: an EspoCRM installation may itself contain an installed copy of this module, which must not shadow the
// source being tested.
spl_autoload_register(function (string $class): void {
    $map = [
        'Espo\\Modules\\Office365Integration\\' => __DIR__ . '/../src/files/custom/Espo/Modules/Office365Integration/',
        'Tests\\Unit\\' => __DIR__ . '/unit/',
    ];

    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (file_exists($file)) {
                require $file;
            }
        }
    }
}, true, true);
