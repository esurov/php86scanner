<?php

declare(strict_types=1);

/**
 * Class-only autoloader for the SCANNED project, used by Rector for type
 * information.
 *
 * Including the project's vendor/autoload.php directly is fragile: Composer's
 * platform_check.php aborts when the PHP running the scan is older than the
 * one the project's dependencies were installed for, and "files" autoloads run
 * arbitrary bootstrap code. This reads Composer's classmap / PSR-4 / PSR-0
 * tables instead and never executes anything but the class files themselves.
 */

(static function (): void {
    $dir = getenv('PHP86SCAN_PROJECT_COMPOSER');
    if (!is_string($dir) || !is_file($dir . '/autoload_psr4.php')) {
        return;
    }

    $classMap = is_file($dir . '/autoload_classmap.php') ? require $dir . '/autoload_classmap.php' : [];
    $psr4 = require $dir . '/autoload_psr4.php';
    $psr0 = is_file($dir . '/autoload_namespaces.php') ? require $dir . '/autoload_namespaces.php' : [];
    krsort($psr4); // longest prefix first

    $find = static function (array $map, string $class, callable $relative): ?string {
        foreach ($map as $prefix => $dirs) {
            if ($prefix !== '' && !str_starts_with($class, (string) $prefix)) {
                continue;
            }
            $rel = $relative((string) $prefix);
            foreach ((array) $dirs as $d) {
                if (is_file($d . '/' . $rel)) {
                    return $d . '/' . $rel;
                }
            }
        }

        return null;
    };

    spl_autoload_register(static function (string $class) use ($classMap, $psr4, $psr0, $find): void {
        $file = $classMap[$class]
            ?? $find($psr4, $class, static fn (string $p): string => str_replace('\\', '/', substr($class, strlen($p))) . '.php')
            ?? $find($psr0, $class, static fn (string $p): string => str_replace(['\\', '_'], '/', $class) . '.php');
        if ($file !== null) {
            require_once $file;
        }
    });
})();
