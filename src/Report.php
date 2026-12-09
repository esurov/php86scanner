<?php

declare(strict_types=1);

namespace Php86Scan;

final class Report
{
    public function __construct(
        private readonly Output $out,
        private readonly string $baseDir,
        private readonly string $from = '',
    ) {
    }

    /** @param array<string, Finding> $findings */
    public function text(array $findings, bool $verbose): void
    {
        if ($findings === []) {
            $this->out->line($this->out->paint('No PHP ' . Scanner::TARGET . ' compatibility problems found.', '32'));

            return;
        }

        $byFile = [];
        foreach ($findings as $f) {
            $byFile[$f->file][] = $f;
        }

        foreach ($byFile as $file => $items) {
            $this->out->line($this->out->paint($this->rel($file), '1'));
            foreach ($items as $f) {
                $sev = match ($f->severity) {
                    Finding::ERROR => $this->out->paint('BREAKS    ', '31;1'),
                    Finding::BROKEN_NOW => $this->out->paint('BROKEN NOW', '35'),
                    Finding::DEPRECATED => $this->out->paint('DEPRECATED', '33'),
                    default => $this->out->paint('REVIEW    ', '36'),
                };
                $pad = str_repeat(' ', 20);
                $rows = $f->messages;
                foreach ($f->fixes as $fix) {
                    if ($f->messages === []) {
                        $rows[] = $fix['text']; // only Rector saw it
                    }
                }
                foreach ($rows as $i => $msg) {
                    $this->out->line(($i === 0 ? sprintf('  %5d  %s  ', $f->line, $sev) : $pad) . $msg);
                }
                foreach ($f->fixes as $fix) {
                    $this->out->line($pad . ($fix['fix']
                        ? $this->out->paint('-> auto-fix: ' . $fix['rule'], '32')
                        : $this->out->paint('-> no auto-fix (' . $fix['rule'] . '): ' . $fix['reason'], '2')));
                }
                if ($verbose) {
                    $this->out->line($pad . $this->out->paint(implode(', ', $f->sources), '2'));
                }
            }
            $this->out->line();
        }

        $this->summary($findings);
    }

    /** @param array<string, Finding> $findings */
    public function summary(array $findings): void
    {
        $count = [Finding::ERROR => 0, Finding::BROKEN_NOW => 0, Finding::DEPRECATED => 0, Finding::CHANGED => 0];
        $files = [];
        $fixable = 0;
        foreach ($findings as $f) {
            $count[$f->severity]++;
            $files[$f->file] = true;
            $fixable += $f->hasAutoFix() ? 1 : 0;
        }
        $this->out->line(sprintf(
            '%d location(s) in %d file(s): %s, %s, %s, %s.',
            count($findings),
            count($files),
            $this->out->paint($count[Finding::ERROR] . ' break on ' . Scanner::TARGET, '31;1'),
            $this->out->paint($count[Finding::BROKEN_NOW] . ' already broken' . ($this->from !== '' ? ' on ' . $this->from : '') . ' (dead code or latent bug)', '35'),
            $this->out->paint($count[Finding::DEPRECATED] . ' deprecated', '33'),
            $this->out->paint($count[Finding::CHANGED] . ' to review', '36'),
        ));
        if ($fixable > 0) {
            $this->out->line(sprintf(
                '%d location(s) have an automatic minimal fix (other issues on those lines may remain): run %s',
                $fixable,
                $this->out->paint('php86scan fix', '1'),
            ));
        }
    }

    /** @param array<string, Finding> $findings */
    public function json(array $findings, string $from): string
    {
        $items = array_values(array_map(function (Finding $f): array {
            $a = $f->toArray();
            $a['file'] = $this->rel($f->file);

            return $a;
        }, $findings));

        return json_encode([
            'target' => Scanner::TARGET,
            'from' => $from,
            'count' => count($items),
            'findings' => $items,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    /** @param array<string, mixed> $rectorJson */
    public function diffs(array $rectorJson): void
    {
        foreach ($rectorJson['file_diffs'] ?? [] as $diff) {
            $this->out->line($this->out->paint($this->rel(realpath($diff['file']) ?: $diff['file']), '1'));
            $rules = array_map(static fn (string $r): string => substr(strrchr($r, '\\') ?: $r, 1), $diff['applied_rectors'] ?? []);
            $this->out->line($this->out->paint('  rules: ' . implode(', ', $rules), '2'));
            foreach (explode("\n", rtrim((string) $diff['diff'])) as $l) {
                if (str_starts_with($l, '--- Original') || str_starts_with($l, '+++ New')) {
                    continue;
                }
                $this->out->line(match (true) {
                    str_starts_with($l, '+') => $this->out->paint($l, '32'),
                    str_starts_with($l, '-') => $this->out->paint($l, '31'),
                    str_starts_with($l, '@@') => $this->out->paint($l, '36'),
                    default => $l,
                });
            }
            $this->out->line();
        }
    }

    public function rel(string $file): string
    {
        $base = rtrim($this->baseDir, '/') . '/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }
}
