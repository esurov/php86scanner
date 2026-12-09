<?php

declare(strict_types=1);

namespace Php86Scan;

/**
 * Runs PHPCS+PHPCompatibility and Rector (dry-run) and merges the result into
 * one list of findings keyed by file:line.
 */
final class Scanner
{
    public const TARGET = '8.6';

    /**
     * PHPCompatibility "New*" sniffs only report features that do not exist in
     * older versions - irrelevant when upgrading. These few, however, report
     * changed defaults / semantics, i.e. code that silently behaves differently.
     */
    private const KEEP_NEW_SNIFFS = [
        'FunctionNameRestrictions.NewMagicMethods',
        'Variables.NewUniformVariableSyntax',
        'ParameterValues.NewHTMLEntitiesEncodingDefault',
        'ParameterValues.NewHTMLEntitiesFlagsDefault',
        'ParameterValues.NewIconvMbstringCharsetDefault',
        'ParameterValues.NewIDNVariantDefault',
        'ParameterValues.NewTrimCharactersDefault',
        'ParameterValues.NewNumberFormatMultibyteSeparators',
        'ParameterValues.NewPasswordAlgoConstantValues',
        'ParameterValues.NewArrayReduceInitialType',
    ];

    /** @param list<string> $exclude user supplied --exclude patterns */
    public function __construct(
        private readonly string $toolRoot,
        private readonly Catalog $catalog,
        private readonly Output $out,
        private readonly array $exclude = [],
    ) {
    }

    /**
     * @param list<string> $paths absolute paths
     * @return array{findings: array<string, Finding>, rector: array<string, mixed>}
     */
    public function scan(array $paths, string $from, bool $optIn, bool $usePhpcs = true, bool $useRector = true): array
    {
        $findings = [];
        $rector = ['file_diffs' => []];

        if ($usePhpcs) {
            $this->out->status('Running PHPCS + PHPCompatibility (testVersion ' . $from . '-' . self::TARGET . ') ...');
            foreach ($this->runPhpcs($paths, $from) as [$file, $line, $severity, $source, $message]) {
                $this->add($findings, $file, $line, $severity, $source, $message);
            }
        }

        if ($useRector) {
            $this->out->status('Running Rector (dry-run, curated breaking-change rules only) ...');
            $rector = $this->runRector($paths, $this->catalog->scanIndexes($optIn, $from), dryRun: true);
            foreach ($rector['file_diffs'] ?? [] as $diff) {
                $file = $this->abs($diff['file']);
                $lines = @file($file, FILE_IGNORE_NEW_LINES) ?: [];
                $changedLines = self::changedOriginalLines((string) ($diff['diff'] ?? ''));
                foreach ($diff['changes'] ?? [] as $change) {
                    // Rector reports the start line of the changed node (e.g. the
                    // `switch`), move it to the first line that really changes.
                    $line = self::firstChangedLineFrom((int) $change['line'], $changedLines);
                    $match = $this->catalog->match($change['rector'], $lines[$line - 1] ?? '');
                    if ($match === null) {
                        continue;
                    }
                    [$index, $entry] = $match;
                    $key = $file . ':' . $line;
                    $severity = $entry['severity'] === Finding::ERROR && version_compare($entry['since'], $from, '<=')
                        ? Finding::BROKEN_NOW
                        : $entry['severity'];
                    $findings[$key] ??= new Finding($file, $line, $severity);
                    $findings[$key]->addFix(
                        substr(strrchr($entry['rule'], '\\') ?: $entry['rule'], 1),
                        sprintf('%s (since PHP %s)', $entry['note'], $entry['since']),
                        $severity,
                        $this->catalog->fixBlockedReason($index, $from),
                    );
                }
            }
        }

        uasort($findings, static fn (Finding $a, Finding $b): int => [$a->file, $a->line] <=> [$b->file, $b->line]);

        return ['findings' => $findings, 'rector' => $rector];
    }

    /**
     * @param list<string> $paths
     * @param list<int> $ruleIndexes
     * @return array<string, mixed> decoded Rector JSON output
     */
    public function runRector(array $paths, array $ruleIndexes, bool $dryRun): array
    {
        $rulesFile = tempnam(sys_get_temp_dir(), 'php86scan-rules');
        file_put_contents($rulesFile, json_encode(array_values($ruleIndexes)));

        $env = [
            'PHP86SCAN_RULES' => $rulesFile,
            'PHP86SCAN_CACHE' => sys_get_temp_dir() . '/php86scan-rector-' . md5(implode('|', $paths)),
        ];
        $autoload = $this->findProjectAutoload($paths);
        if ($autoload !== null && is_file(dirname($autoload) . '/composer/autoload_psr4.php')) {
            // Loaded by config/safe-autoload.php (class-only, no platform check).
            $env['PHP86SCAN_PROJECT_COMPOSER'] = dirname($autoload) . '/composer';
        }

        $env['PHP86SCAN_SKIP'] = json_encode(array_merge($this->findVendorDirs($paths), $this->excludePatterns()));

        // Run from a neutral directory: Rector would otherwise require the
        // project's vendor/autoload.php from the cwd itself (see writeSafeAutoload).
        $cwd = sys_get_temp_dir() . '/php86scan-cwd';
        @mkdir($cwd, 0777, true);

        $cmd = array_merge(
            [PHP_BINARY, $this->toolRoot . '/vendor/bin/rector', 'process'],
            $paths,
            ['--config', $this->toolRoot . '/config/rector.php', '--output-format=json', '--no-progress-bar', '--clear-cache'],
            $dryRun ? ['--dry-run'] : [],
        );

        try {
            [$code, $stdout, $stderr] = Process::run($cmd, $env, $cwd);
        } finally {
            @unlink($rulesFile);
        }

        $json = self::decodeJson($stdout);
        if ($json === null) {
            throw new \RuntimeException("Rector failed (exit code $code):\n" . trim($stderr . "\n" . $stdout));
        }
        foreach ($json['errors'] ?? [] as $error) {
            $file = (string) ($error['file'] ?? '?');
            if ($file !== '?' && !str_starts_with($file, '/')) {
                $file = realpath($cwd . '/' . $file) ?: $file;
            }
            $this->out->warn(sprintf('Rector could not process %s: %s', $file, $error['message'] ?? ''));
        }
        // Rector prints paths relative to its cwd: make them absolute.
        foreach ($json['file_diffs'] ?? [] as $i => $diff) {
            $file = (string) $diff['file'];
            if (!str_starts_with($file, '/')) {
                $file = realpath($cwd . '/' . $file) ?: $file;
            }
            $json['file_diffs'][$i]['file'] = $file;
        }

        return $json;
    }

    /**
     * @param list<string> $paths
     * @return iterable<array{0:string,1:int,2:string,3:string,4:string}>
     */
    private function runPhpcs(array $paths, string $from): iterable
    {
        $cmd = array_merge(
            [PHP_BINARY, $this->toolRoot . '/vendor/bin/phpcs'],
            [
                '--standard=PHPCompatibility',
                '--runtime-set', 'testVersion', $from . '-' . self::TARGET,
                '--report=json',
                '-q',
                '--no-colors',
                '--extensions=php,inc,phtml,module,install',
                '--ignore=' . implode(',', array_merge(['*/vendor/*', '*/node_modules/*'], array_map(
                    static fn (string $d): string => $d . '/*',
                    $this->findVendorDirs($paths),
                ), $this->excludePatterns())),
                '--parallel=' . self::cpuCount(),
                '--exclude=' . implode(',', $this->excludedSniffs()),
            ],
            $paths,
        );

        [$code, $stdout, $stderr] = Process::run($cmd);
        $json = self::decodeJson($stdout);
        if ($json === null) {
            throw new \RuntimeException("PHPCS failed (exit code $code):\n" . trim($stderr . "\n" . $stdout));
        }

        foreach ($json['files'] ?? [] as $file => $data) {
            foreach ($data['messages'] ?? [] as $m) {
                $source = (string) $m['source'];
                $message = (string) $m['message'];
                if ($source === 'Internal.NoCodeFound' || str_starts_with($source, 'Internal.LineEndings')) {
                    continue; // templates without PHP code (e.g. Blade), not a compatibility issue
                }
                if ($m['type'] === 'ERROR') {
                    $severity = Finding::ERROR;
                } elseif (stripos($message, 'deprecated') !== false) {
                    $severity = Finding::DEPRECATED;
                } else {
                    $severity = Finding::CHANGED;
                }
                if (str_contains($source, '.New')) {
                    $severity = Finding::CHANGED;
                }
                // "Since PHP 7.0, func_get_args() reports ..." while the code already
                // runs on a newer version: that behaviour is already in effect.
                if ($severity !== Finding::DEPRECATED
                    && preg_match('/^Since PHP (\d+(?:\.\d+)?)\b/', $message, $mm)
                    && version_compare(self::normalizeVersion($mm[1]), $from, '<=')
                ) {
                    continue;
                }
                // "... removed since PHP 7.0" while the code already runs on 8.2:
                // not an upgrade problem, the code path is already broken today.
                if (in_array($severity, [Finding::ERROR, Finding::DEPRECATED], true)
                    && preg_match('/removed (?:since|in) PHP (\d+(?:\.\d+)?)/i', $message, $mm)
                    && version_compare(self::normalizeVersion($mm[1]), $from, '<=')
                ) {
                    $severity = Finding::BROKEN_NOW;
                }
                // Parse errors / internal PHPCS problems are real problems too.
                yield [$this->abs((string) $file), (int) $m['line'], $severity, 'phpcs:' . $source, $message];
            }
        }
    }

    /** @return list<string> */
    private function excludedSniffs(): array
    {
        $dir = $this->toolRoot . '/vendor/phpcompatibility/php-compatibility/PHPCompatibility/Sniffs';
        $out = [];
        foreach (glob($dir . '/*/New*Sniff.php') ?: [] as $path) {
            $code = basename(dirname($path)) . '.' . basename($path, 'Sniff.php');
            if (!in_array($code, self::KEEP_NEW_SNIFFS, true)) {
                $out[] = 'PHPCompatibility.' . $code;
            }
        }
        // "Method name __foo is discouraged": naming advice, not a compatibility problem.
        $out[] = 'PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames';

        return $out;
    }

    /**
     * Original-file line numbers of removed/changed lines in a unified diff.
     *
     * @return list<int>
     */
    public static function changedOriginalLines(string $diff): array
    {
        $out = [];
        $orig = 0;
        foreach (explode("\n", $diff) as $l) {
            if (preg_match('/^@@ -(\d+)/', $l, $m)) {
                $orig = (int) $m[1];
            } elseif (str_starts_with($l, '---') || str_starts_with($l, '+++')) {
                continue;
            } elseif (str_starts_with($l, '-')) {
                $out[] = $orig++;
            } elseif (str_starts_with($l, '+')) {
                continue;
            } elseif ($orig > 0) {
                $orig++;
            }
        }

        return $out;
    }

    /** @param list<int> $changed */
    private static function firstChangedLineFrom(int $line, array $changed): int
    {
        foreach ($changed as $c) {
            if ($c >= $line) {
                return $c;
            }
        }

        return $line;
    }

    /** @param array<string, Finding> $findings */
    private function add(array &$findings, string $file, int $line, string $severity, string $source, string $message): Finding
    {
        $key = $file . ':' . $line;
        $findings[$key] ??= new Finding($file, $line, $severity);
        $findings[$key]->addSource($source, $message, $severity);

        return $findings[$key];
    }

    /** @param list<string> $paths */
    private function findProjectAutoload(array $paths): ?string
    {
        foreach ($this->findVendorDirs($paths) as $vendorDir) {
            if (is_file($vendorDir . '/autoload.php')) {
                return $vendorDir . '/autoload.php';
            }
        }

        return null;
    }

    /**
     * Composer vendor directories of the scanned project(s), honouring
     * composer.json "config.vendor-dir" (e.g. "packages"). These are always
     * excluded from the scan, even if the user passes the project root.
     *
     * @param list<string> $paths
     * @return list<string> absolute paths
     */
    private function findVendorDirs(array $paths): array
    {
        $found = [];
        foreach ($paths as $path) {
            $dir = is_dir($path) ? $path : dirname($path);
            for ($i = 0; $i < 6 && $dir !== dirname($dir); $i++, $dir = dirname($dir)) {
                if (realpath($dir) === realpath($this->toolRoot)) {
                    break;
                }
                if (!is_file($dir . '/composer.json')) {
                    continue;
                }
                $composer = json_decode((string) file_get_contents($dir . '/composer.json'), true);
                $vendor = is_array($composer) ? ($composer['config']['vendor-dir'] ?? 'vendor') : 'vendor';
                $vendorPath = realpath(str_starts_with($vendor, '/') ? $vendor : $dir . '/' . $vendor);
                if ($vendorPath !== false && !in_array($vendorPath, $found, true)) {
                    $found[] = $vendorPath;
                }
                break; // nearest composer.json wins for this path
            }
        }

        return $found;
    }

    private function abs(string $file): string
    {
        return realpath($file) ?: $file;
    }

    /** @return array<string, mixed>|null */
    private static function decodeJson(string $stdout): ?array
    {
        $start = strpos($stdout, '{');
        if ($start === false) {
            return null;
        }
        $data = json_decode(substr($stdout, $start), true);

        return is_array($data) ? $data : null;
    }

    /**
     * fnmatch patterns of everything that is never scanned or fixed.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function skipPatterns(array $paths): array
    {
        return array_merge(
            ['*/vendor/*', '*/node_modules/*'],
            array_map(static fn (string $d): string => $d . '/*', $this->findVendorDirs($paths)),
            $this->excludePatterns(),
        );
    }

    /** "7" -> "7.0" so version_compare("7", "7.0") does not surprise. */
    private static function normalizeVersion(string $v): string
    {
        return str_contains($v, '.') ? $v : $v . '.0';
    }

    /**
     * --exclude values -> path patterns understood by both PHPCS and Rector.
     * "api/cache" becomes "* /api/cache/*" (without the space); patterns that
     * already contain "*" are used as given.
     *
     * @return list<string>
     */
    private function excludePatterns(): array
    {
        return array_map(
            static fn (string $p): string => str_contains($p, '*') ? $p : '*/' . trim($p, '/') . '/*',
            $this->exclude,
        );
    }

    private static function cpuCount(): int
    {
        $n = (int) trim((string) @shell_exec('getconf _NPROCESSORS_ONLN 2>/dev/null'));

        return max(1, min($n ?: 4, 16));
    }
}
