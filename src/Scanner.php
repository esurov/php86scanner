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

    public function __construct(
        private readonly string $toolRoot,
        private readonly Catalog $catalog,
        private readonly Output $out,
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
                    $findings[$key] ??= new Finding($file, $line, $entry['severity']);
                    $findings[$key]->addFix(
                        substr(strrchr($entry['rule'], '\\') ?: $entry['rule'], 1),
                        sprintf('%s (since PHP %s)', $entry['note'], $entry['since']),
                        $entry['severity'],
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
            $this->out->warn(sprintf('Rector could not process %s: %s', $error['file'] ?? '?', $error['message'] ?? ''));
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
                '--ignore=*/vendor/*,*/node_modules/*',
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
                if ($source === 'Internal.NoCodeFound') {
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

        return $out;
    }

    /**
     * Original-file line numbers of removed/changed lines in a unified diff.
     *
     * @return list<int>
     */
    private static function changedOriginalLines(string $diff): array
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
        foreach ($paths as $path) {
            $dir = is_dir($path) ? $path : dirname($path);
            for ($i = 0; $i < 6 && $dir !== dirname($dir); $i++, $dir = dirname($dir)) {
                if (is_file($dir . '/vendor/autoload.php') && realpath($dir) !== realpath($this->toolRoot)) {
                    return $dir . '/vendor/autoload.php';
                }
            }
        }

        return null;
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

    private static function cpuCount(): int
    {
        $n = (int) trim((string) @shell_exec('getconf _NPROCESSORS_ONLN 2>/dev/null'));

        return max(1, min($n ?: 4, 16));
    }
}
