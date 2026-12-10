<?php
/*
 * Test bootstrap. Uses Composer's autoloader when `composer install` was run; otherwise set ESPOCRM_DIR to an
 * EspoCRM installation to borrow its vendor directory (Guzzle) and use a minimal PSR-4 loader for this module.
 */

$composer = __DIR__ . '/../vendor/autoload.php';

if (file_exists($composer)) {
    require $composer;

    return;
}

$espo = getenv('ESPOCRM_DIR');

if (!$espo || !file_exists($espo . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run `composer install`, or set ESPOCRM_DIR to an EspoCRM installation.\n");
    exit(1);
}

require $espo . '/vendor/autoload.php';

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
