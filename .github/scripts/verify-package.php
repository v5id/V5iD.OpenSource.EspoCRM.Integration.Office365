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
 * Checks that a built package has the layout EspoCRM's extension installer expects, before it is published.
 *
 *   php .github/scripts/verify-package.php <zip> [expected-version]
 *
 * Exits non-zero, with one line per problem, if anything is wrong.
 */

declare(strict_types=1);

$paths = glob($argv[1] ?? '') ?: [];
$expectedVersion = $argv[2] ?? null;

if (count($paths) !== 1) {
    fwrite(STDERR, "Usage: php verify-package.php <zip> [expected-version] (the path must match exactly one file)\n");
    exit(2);
}

$path = $paths[0];
$zip = new ZipArchive();

if ($zip->open($path, ZipArchive::RDONLY) !== true) {
    fwrite(STDERR, "Cannot open $path as a zip archive.\n");
    exit(1);
}

$errors = [];
$names = [];

for ($i = 0; $i < $zip->numFiles; $i++) {
    $names[] = (string) $zip->getNameIndex($i);
}

// Every entry must sit under one of the three roots the installer knows, or be one of the licence files at the root,
// with forward slashes and no traversal.
$legalFiles = ['LICENSE', 'NOTICE'];

foreach ($names as $name) {
    if (str_contains($name, '\\')) {
        $errors[] = "Entry uses a backslash: $name";
    }

    if (str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name)) {
        $errors[] = "Entry escapes the package root: $name";
    }

    if (
        $name !== 'manifest.json' &&
        !in_array($name, $legalFiles, true) &&
        !str_starts_with($name, 'files/') &&
        !str_starts_with($name, 'scripts/')
    ) {
        $errors[] = "Unexpected entry outside manifest.json, LICENSE, NOTICE, files/ and scripts/: $name";
    }
}

// The licence files must be complete: LICENSE is the GNU AGPL, NOTICE names the copyright holder.
$license = (string) $zip->getFromName('LICENSE');
$notice = (string) $zip->getFromName('NOTICE');

if ($license !== '' && !str_contains($license, 'GNU AFFERO GENERAL PUBLIC LICENSE')) {
    $errors[] = 'LICENSE does not contain the GNU Affero General Public License.';
}

if ($notice !== '' && !preg_match('/^Copyright \(C\) \d{4}/m', $notice)) {
    $errors[] = 'NOTICE has no copyright line.';
}

// manifest.json at the root, with the fields EspoCRM reads.
$manifestJson = $zip->getFromName('manifest.json');
$manifest = null;

if ($manifestJson === false) {
    $errors[] = 'manifest.json is missing from the package root.';
} else {
    try {
        $decoded = json_decode($manifestJson, true, 16, JSON_THROW_ON_ERROR);

        // Valid JSON can still be null, a scalar or a list; only an object has the fields checked below.
        // (An empty object decodes to [], which array_is_list() also rejects: it has none of the fields anyway.)
        if (is_array($decoded) && !array_is_list($decoded)) {
            $manifest = $decoded;
        } else {
            $errors[] = 'manifest.json must be a JSON object, got ' . get_debug_type($decoded) . '.';
        }
    } catch (JsonException $e) {
        $errors[] = 'manifest.json is not valid JSON: ' . $e->getMessage();
    }
}

if (is_array($manifest)) {
    foreach (['name', 'module', 'version', 'acceptableVersions', 'releaseDate', 'author'] as $key) {
        if (empty($manifest[$key])) {
            $errors[] = "manifest.json has no '$key'.";
        }
    }

    $version = (string) ($manifest['version'] ?? '');

    if ($expectedVersion !== null && $version !== $expectedVersion) {
        $errors[] = "manifest.json version is '$version', expected '$expectedVersion'.";
    }

    if ($version !== '' && basename($path) !== "office365-integration-$version.zip") {
        $errors[] = "File name " . basename($path) . " does not match manifest version '$version'.";
    }

    $module = (string) ($manifest['module'] ?? '');

    $required = [
        "files/custom/Espo/Modules/$module/Resources/module.json",
        "files/custom/Espo/Modules/$module/Binding.php",
        'scripts/AfterInstall.php',
        'scripts/BeforeUninstall.php',
        // The licence travels with every copy of the package.
        'LICENSE',
        'NOTICE',
    ];

    foreach ($required as $file) {
        if (!in_array($file, $names, true)) {
            $errors[] = "Required file is missing: $file";
        }
    }
}

$zip->close();

if ($errors) {
    foreach ($errors as $error) {
        echo "::error title=Package check::$error\n";
    }

    exit(1);
}

printf(
    "%s OK: %d entries, version %s, module %s.\n",
    basename($path),
    count($names),
    $manifest['version'],
    $manifest['module']
);
