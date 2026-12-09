<?php

declare(strict_types=1);

/**
 * Rector config used by php86scan. Never use the stock php86 / up-to-php86
 * sets here: they also contain modernization rules.
 *
 * Driven by environment variables set by bin/php86scan:
 *   PHP86SCAN_RULES     path to a JSON file with the list of catalog indexes to enable
 *   PHP86SCAN_CACHE     cache directory
 *   PHP86SCAN_SKIP      JSON list of extra directories to skip (project vendor-dir)
 *   PHP86SCAN_PROJECT_COMPOSER  optional vendor/composer dir of the scanned project
 *                               (class-only autoloading for better type inference)
 */

use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

return static function (RectorConfig $config): void {
    $catalog = require __DIR__ . '/rules.php';

    $enabled = array_keys($catalog);
    $rulesFile = getenv('PHP86SCAN_RULES');
    if (is_string($rulesFile) && $rulesFile !== '' && is_file($rulesFile)) {
        $enabled = json_decode((string) file_get_contents($rulesFile), true, 512, JSON_THROW_ON_ERROR);
    }

    foreach ($enabled as $index) {
        $entry = $catalog[$index] ?? null;
        if ($entry === null || !class_exists($entry['rule'])) {
            continue; // rule renamed/removed in a newer Rector: ignore instead of crashing
        }
        if (isset($entry['config'])) {
            $config->ruleWithConfiguration($entry['rule'], $entry['config']);
        } else {
            $config->rule($entry['rule']);
        }
    }

    // Rules gate themselves on the target version; the target is 8.6.
    $config->phpVersion(PhpVersion::PHP_86);

    // Keep the output as close to the original as possible.
    $config->importNames(false, false);
    $config->removeUnusedImports(false);

    $cache = getenv('PHP86SCAN_CACHE');
    $config->cacheDirectory(is_string($cache) && $cache !== '' ? $cache : sys_get_temp_dir() . '/php86scan-rector');

    $composerDir = getenv('PHP86SCAN_PROJECT_COMPOSER');
    if (is_string($composerDir) && $composerDir !== '' && is_dir($composerDir)) {
        $config->autoloadPaths([__DIR__ . '/safe-autoload.php']);
    }

    // Composer vendor-dir of the scanned project if it is not called "vendor".
    $extraSkip = json_decode((string) getenv('PHP86SCAN_SKIP'), true);
    $config->skip(array_merge(['*/vendor/*', '*/node_modules/*'], is_array($extraSkip) ? $extraSkip : []));
};
