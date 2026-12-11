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
 * Builds the installable EspoCRM extension package:
 *   php build.php                    -> build/office365-integration-<version>.zip  (version from src/manifest.json)
 *   php build.php --version=1.0.0    -> build/office365-integration-1.0.0.zip      (overrides the manifest version;
 *                                                                                   used by the release workflow)
 *
 * The package root holds manifest.json, files/ (copied over the EspoCRM root) and scripts/, plus LICENSE (the GNU AGPL)
 * and NOTICE (copyright and licence), so the licence travels with every copy. EspoCRM's installer reads manifest.json
 * and scripts/ and copies files/ only; LICENSE and NOTICE stay in the uploaded package.
 */

declare(strict_types=1);

$root = __DIR__;
$src = $root . '/src';

$manifest = json_decode((string) file_get_contents($src . '/manifest.json'), true, 16, JSON_THROW_ON_ERROR);
$manifest['releaseDate'] = gmdate('Y-m-d');

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--version=')) {
        $manifest['version'] = ltrim(substr($arg, strlen('--version=')), 'v');
    } else {
        fwrite(STDERR, "Unknown argument '$arg'. Usage: php build.php [--version=X.Y.Z]\n");
        exit(1);
    }
}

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

foreach (['LICENSE', 'NOTICE'] as $legal) {
    if (!is_file("$root/$legal")) {
        fwrite(STDERR, "$legal is missing from the repository root.\n");
        exit(1);
    }

    $zip->addFile("$root/$legal", $legal);
    $count++;
}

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
