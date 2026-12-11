<?php
/*
 * Builds the installable EspoCRM extension package:
 *   php build.php            -> build/office365-integration-<version>.zip
 *
 * The package root holds manifest.json, files/ (copied over the EspoCRM root) and scripts/.
 */

declare(strict_types=1);

$root = __DIR__;
$src = $root . '/src';

$manifest = json_decode((string) file_get_contents($src . '/manifest.json'), true, 16, JSON_THROW_ON_ERROR);
$manifest['releaseDate'] = gmdate('Y-m-d');

$version = $manifest['version'];

if (!preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/', $version)) {
    fwrite(STDERR, "Invalid version '$version'.\n");
    exit(1);
}

$buildDir = $root . '/build';

if (!is_dir($buildDir) && !mkdir($buildDir, 0775, true)) {
    fwrite(STDERR, "Cannot create $buildDir.\n");
    exit(1);
}

$target = "$buildDir/office365-integration-$version.zip";

if (file_exists($target)) {
    unlink($target);
}

$zip = new ZipArchive();

if ($zip->open($target, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Cannot create $target.\n");
    exit(1);
}

$zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$count = 0;

foreach (['files', 'scripts'] as $dir) {
    $base = "$src/$dir";

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    $paths = [];

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        $paths[] = $file->getPathname();
    }

    sort($paths);

    foreach ($paths as $path) {
        $relative = $dir . '/' . str_replace('\\', '/', substr($path, strlen($base) + 1));
        $zip->addFile($path, $relative);
        $count++;
    }
}

$zip->close();

echo "Built $target ($count files).\n";
