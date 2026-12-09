<?php

declare(strict_types=1);

namespace Php86Scan;

final class Application
{
    private const USAGE = <<<'TXT'
php86scan - find code that breaks or is deprecated on PHP 8.6

Usage:
  php86scan scan  [options] <path>...   Report problems (read-only, default command)
  php86scan fix   [options] <path>...   Show the minimal auto-fixes, ask, then apply them
  php86scan rules                       List the Rector rules used and what they fix

Options:
  --from=X.Y            PHP version the code runs on today (default 7.4).
                        Used for the PHPCompatibility range and to avoid fixes
                        that would not run on that version.
  --format=text|json    Output format of `scan` (default text)
  --output=FILE         Write the report to FILE instead of stdout
  --min-severity=LEVEL  Only report findings of at least LEVEL:
                        changed (default) | deprecated | broken-now | error
                        (e.g. `deprecated` hides the many trim() REVIEW notes)
  --fail-on=LEVEL       Exit 1 if a finding of at least LEVEL exists:
                        error | broken-now | deprecated (default) | changed | never
  --include-null-args   Also detect/fix null passed to non-nullable string
                        parameters of internal functions (8.1 deprecation;
                        heuristic, can be noisy)
  --exclude=A,B         Skip these directories/patterns (e.g. api/cache,public/db999
                        or *.tpl.php). vendor/, node_modules/ and the Composer
                        vendor-dir are always skipped.
  --no-phpcs            Skip PHPCS/PHPCompatibility
  --no-rector           Skip Rector
  -v, --verbose         Show which tool/rule reported each finding
  -y, --yes             `fix`: do not ask for confirmation
  --no-color            Disable colours
  -h, --help            Show this help

Exit codes: 0 = clean, 1 = findings at/above --fail-on, 2 = tool error,
            3 = fix aborted by the user.
TXT;

    private string $root;

    public function __construct()
    {
        $this->root = dirname(__DIR__);
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        [$command, $paths, $opt] = $this->parse(array_slice($argv, 1));

        $color = !isset($opt['no-color']) && getenv('NO_COLOR') === false && stream_isatty(STDOUT)
            && !(($opt['format'] ?? 'text') === 'json' && !isset($opt['output']));
        $out = new Output($color);

        if (isset($opt['help'])) {
            $out->line(self::USAGE);

            return 0;
        }

        $catalog = new Catalog($this->root . '/config/rules.php');
        if ($command === 'rules') {
            return $this->listRules($out);
        }

        if ($paths === []) {
            fwrite(STDERR, "No path given.\n\n" . self::USAGE . "\n");

            return 2;
        }
        $abs = [];
        foreach ($paths as $p) {
            $real = realpath($p);
            if ($real === false) {
                fwrite(STDERR, "Path not found: $p\n");

                return 2;
            }
            $abs[] = $real;
        }

        $from = (string) ($opt['from'] ?? '7.4');
        if (!preg_match('/^\d\.\d$/', $from) || version_compare($from, Scanner::TARGET, '>=')) {
            fwrite(STDERR, "--from must look like 7.4 / 8.1 and be lower than " . Scanner::TARGET . "\n");

            return 2;
        }

        $exclude = isset($opt['exclude']) && is_string($opt['exclude'])
            ? array_values(array_filter(array_map('trim', explode(',', $opt['exclude']))))
            : [];
        $scanner = new Scanner($this->root, $catalog, $out, $exclude);
        $report = new Report($out, (string) getcwd(), $from);
        $optIn = isset($opt['include-null-args']);

        try {
            return match ($command) {
                'scan' => $this->scan($scanner, $report, $out, $abs, $from, $optIn, $opt),
                'fix' => $this->fix($scanner, $report, $catalog, $out, $abs, $from, $optIn, $opt),
                default => throw new \InvalidArgumentException("Unknown command: $command"),
            };
        } catch (\Throwable $e) {
            fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }
    }

    /** @param list<string> $paths */
    private function scan(Scanner $scanner, Report $report, Output $out, array $paths, string $from, bool $optIn, array $opt): int
    {
        $result = $scanner->scan($paths, $from, $optIn, !isset($opt['no-phpcs']), !isset($opt['no-rector']));
        $findings = $this->filter($result['findings'], $opt);

        $format = $opt['format'] ?? 'text';
        if ($format === 'json') {
            $json = $report->json($findings, $from);
            isset($opt['output']) ? file_put_contents($opt['output'], $json) : fwrite(STDOUT, $json);
        } elseif (isset($opt['output'])) {
            $fh = fopen($opt['output'], 'w') ?: throw new \RuntimeException('Cannot write ' . $opt['output']);
            (new Report(new Output(false, false, $fh), (string) getcwd(), $from))->text($findings, isset($opt['verbose']));
            fclose($fh);
            $out->status('Report written to ' . $opt['output']);
        } else {
            $report->text($findings, isset($opt['verbose']));
        }

        return $this->exitCode($findings, $opt['fail-on'] ?? 'deprecated');
    }

    /** @param list<string> $paths */
    private function fix(Scanner $scanner, Report $report, Catalog $catalog, Output $out, array $paths, string $from, bool $optIn, array $opt): int
    {
        $indexes = $catalog->fixIndexes($optIn, $from);

        // Some fixes only become visible after others were applied (e.g. a class
        // cannot be analysed while it still contains PHP-8-invalid syntax), so
        // repeat preview -> confirm -> apply until nothing changes any more.
        for ($round = 1; $round <= 5; $round++) {
            $out->status(sprintf('Computing minimal fixes, round %d (Rector dry-run, breaking-change rules only) ...', $round));
            $preview = $scanner->runRector($paths, $indexes, dryRun: true);
            $diffs = $preview['file_diffs'] ?? [];

            if ($diffs === []) {
                $out->line($round === 1 ? 'Nothing can be fixed automatically.' : 'No further automatic fixes.');
                break;
            }

            $report->diffs($preview);
            $changes = array_sum(array_map(static fn (array $d): int => count($d['changes'] ?? []), $diffs));
            $out->line(sprintf('%d change(s) in %d file(s) will be applied. No other code is touched.', $changes, count($diffs)));

            if ($round === 1) {
                $this->warnIfDirtyGit($out, $paths);
            }

            if (!isset($opt['yes'])) {
                if (!stream_isatty(STDIN)) {
                    $out->warn('Not an interactive terminal: pass --yes to apply the changes.');

                    return 3;
                }
                fwrite(STDOUT, 'Apply these changes? [y/N] ');
                $answer = strtolower(trim((string) fgets(STDIN)));
                if (!in_array($answer, ['y', 'yes'], true)) {
                    $out->line('Aborted, nothing more was changed.');

                    return 3;
                }
            }

            $out->status('Applying fixes ...');
            $applied = $scanner->runRector($paths, $indexes, dryRun: false);
            $changedFiles = array_map(static fn (array $d): string => realpath($d['file']) ?: $d['file'], $applied['file_diffs'] ?? []);
            $out->line(sprintf('Fixed %d file(s).', count($changedFiles)));

            foreach ($this->lint($changedFiles) as $file => $error) {
                $out->warn('Syntax check failed after fix in ' . $report->rel($file) . ': ' . $error);
            }
        }

        $out->line();
        $out->line($out->paint('Remaining problems that need a manual fix:', '1'));
        $result = $scanner->scan($paths, $from, $optIn, !isset($opt['no-phpcs']), !isset($opt['no-rector']));
        $findings = $this->filter($result['findings'], $opt);
        $report->text($findings, isset($opt['verbose']));

        return $this->exitCode($findings, $opt['fail-on'] ?? 'deprecated');
    }

    private function listRules(Output $out): int
    {
        $catalog = require $this->root . '/config/rules.php';
        $out->line(sprintf('%-6s %-11s %-8s %s', 'since', 'severity', 'fix', 'rule / note'));
        foreach ($catalog as $e) {
            $fix = ($e['fix'] ?? true) === false ? 'manual' : (isset($e['requires']) ? '>=' . $e['requires'] : 'yes');
            if ($e['opt_in'] ?? false) {
                $fix .= '*';
            }
            $short = substr(strrchr($e['rule'], '\\') ?: $e['rule'], 1);
            $out->line(sprintf('%-6s %-11s %-8s %s', $e['since'], $e['severity'], $fix, $short));
            $out->line(sprintf('%27s %s', '', $out->paint($e['note'], '2')));
        }
        $out->line();
        $out->line('* only with --include-null-args.   >=X.Y: only fixed when --from is at least X.Y.');
        $out->line('Everything else (and anything Rector cannot rewrite safely) is reported by PHPCompatibility.');

        return 0;
    }

    /**
     * @param list<string> $files
     * @return array<string, string> file => error
     */
    private function lint(array $files): array
    {
        $broken = [];
        foreach ($files as $file) {
            [$code, $stdout, $stderr] = Process::run([PHP_BINARY, '-l', $file]);
            if ($code !== 0) {
                $broken[$file] = trim($stderr . ' ' . $stdout);
            }
        }

        return $broken;
    }

    /** @param list<string> $paths */
    private function warnIfDirtyGit(Output $out, array $paths): void
    {
        $dir = is_dir($paths[0]) ? $paths[0] : dirname($paths[0]);
        [$code, $stdout] = Process::run(['git', '-C', $dir, 'status', '--porcelain', '--', ...$paths]);
        if ($code === 0 && trim($stdout) !== '') {
            $out->warn('There are uncommitted changes in these paths. Commit or stash them first so the fixes are easy to review and revert.');
        } elseif ($code !== 0) {
            $out->warn('Not a git repository: make a backup before applying fixes.');
        }
    }

    /**
     * @param array<string, Finding> $findings
     * @return array<string, Finding>
     */
    private function filter(array $findings, array $opt): array
    {
        $rank = Finding::RANK;
        $min = $rank[$opt['min-severity'] ?? 'changed'] ?? 1;

        return array_filter($findings, static fn (Finding $f): bool => $rank[$f->severity] >= $min);
    }

    /** @param array<string, Finding> $findings */
    private function exitCode(array $findings, string $failOn): int
    {
        $rank = Finding::RANK + ['never' => 99];
        $threshold = $rank[$failOn] ?? 2;
        foreach ($findings as $f) {
            if ($rank[$f->severity] >= $threshold) {
                return 1;
            }
        }

        return 0;
    }


    /**
     * @param list<string> $args
     * @return array{0:string,1:list<string>,2:array<string,string|bool>}
     */
    private function parse(array $args): array
    {
        $command = 'scan';
        $paths = [];
        $opt = [];
        $aliases = ['v' => 'verbose', 'y' => 'yes', 'h' => 'help'];
        foreach ($args as $i => $arg) {
            if (str_starts_with($arg, '--')) {
                [$k, $v] = array_pad(explode('=', substr($arg, 2), 2), 2, true);
                $opt[$k] = $v;
            } elseif (str_starts_with($arg, '-') && strlen($arg) > 1) {
                foreach (str_split(substr($arg, 1)) as $c) {
                    $opt[$aliases[$c] ?? $c] = true;
                }
            } elseif ($i === 0 && in_array($arg, ['scan', 'fix', 'rules'], true)) {
                $command = $arg;
            } else {
                $paths[] = $arg;
            }
        }

        return [$command, $paths, $opt];
    }
}
