<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

// Automated refactoring: modern PHP 8.4 syntax plus a few well-tested rule sets.
// `make rector` applies the changes, `make check` only reports them.
return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/app',
        __DIR__ . '/htdocs/index.php',
        __DIR__ . '/docker',
        __DIR__ . '/tests/php',
    ])
    ->withFileExtensions(['php'])
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
    )
    ->withImportNames(importShortClasses: false, removeUnusedImports: true);
