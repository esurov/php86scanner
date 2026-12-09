<?php

/**
 * Builds dist/php86scan.phar.
 *
 *   composer install --no-dev --optimize-autoloader
 *   php -d phar.readonly=0 build/build-phar.php
 *
 * Rector (which runs PHPStan from a nested phar) and PHPCS (which loads sniffs
 * from real paths) cannot run from inside a phar. The phar therefore unpacks
 * itself once into a versioned cache directory and runs from there:
 *   $PHP86SCAN_HOME, or $XDG_CACHE_HOME/php86scan, or ~/.cache/php86scan
 */

declare(strict_types=1);

if (ini_get('phar.readonly')) {
    fwrite(STDERR, "Run with: php -d phar.readonly=0 build/build-phar.php\n");
    exit(1);
}

$root = dirname(__DIR__);
$dist = $root . '/dist';
$target = $dist . '/php86scan.phar';
@mkdir($dist);
@unlink($target);

$exclude = [
    '#^vendor/phpstan/phpstan/turbo-ext/#',  // optional native extension sources/binaries
    '#^vendor/phpstan/phpstan/phpstan\.phar\.asc$#',
    '#/\.git/#',
    '#/\.github/#',
];

$phar = new Phar($target, 0, 'php86scan.phar');
$phar->startBuffering();

$map = [];
foreach (['bin', 'config', 'src', 'vendor'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->isDir()) {
            continue;
        }
        $rel = substr($file->getPathname(), strlen($root) + 1);
        foreach ($exclude as $re) {
            if (preg_match($re, $rel)) {
                continue 2;
            }
        }
        $map[$rel] = $file->getPathname();
    }
}
foreach (['composer.json', 'LICENSE', 'README.md'] as $f) {
    if (is_file($root . '/' . $f)) {
        $map[$f] = $root . '/' . $f;
    }
}
$files = count($map);
$phar->buildFromIterator(new ArrayIterator($map));

$phar->setStub(<<<'STUB'
#!/usr/bin/env php
<?php
// php86scan self-extracting launcher
if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, "php86scan needs PHP >= 8.1 to run (the scanned code may be any version).\n");
    exit(2);
}
Phar::mapPhar('php86scan.phar');
$sig = (new Phar(__FILE__))->getSignature();
$home = getenv('PHP86SCAN_HOME') ?: ((getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache') . '/php86scan');
$dir = $home . '/' . substr($sig['hash'], 0, 16);
if (!is_file($dir . '/.complete')) {
    @mkdir($home, 0777, true);
    $tmp = $dir . '.tmp' . getmypid();
    (new Phar(__FILE__))->extractTo($tmp, null, true);
    touch($tmp . '/.complete');
    if (!@rename($tmp, $dir)) {         // another process won the race
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}
require $dir . '/vendor/autoload.php';
exit((new Php86Scan\Application())->run($argv));
__HALT_COMPILER();
STUB);

$phar->compressFiles(Phar::GZ);
$phar->setSignatureAlgorithm(Phar::SHA256);
$phar->stopBuffering();
chmod($target, 0755);

printf("Built %s (%d files, %.1f MB)\n", $target, $files, filesize($target) / 1048576);
