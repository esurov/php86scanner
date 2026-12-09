<?php

declare(strict_types=1);

namespace Php86Scan;

final class Finding
{
    public const ERROR = 'error';           // fatal / removed / behaviour gone on 8.6
    public const BROKEN_NOW = 'broken-now'; // removed before the CURRENT version: already
                                            // fails today -> dead code or a latent bug
    public const DEPRECATED = 'deprecated'; // works on 8.6 but emits E_DEPRECATED
    public const CHANGED = 'changed';       // runs, but behaves differently - review

    /** @var list<string> */
    public array $sources = [];

    /**
     * Problems reported by PHPCompatibility.
     *
     * @var list<string>
     */
    public array $messages = [];

    /**
     * Problems found by Rector, each with the information whether `fix` will
     * rewrite it: ['text' => ..., 'rule' => ..., 'fix' => bool, 'reason' => ?string]
     *
     * @var list<array{text:string, rule:string, fix:bool, reason:?string}>
     */
    public array $fixes = [];

    public const RANK = [self::CHANGED => 1, self::DEPRECATED => 2, self::BROKEN_NOW => 3, self::ERROR => 4];

    public function __construct(
        public readonly string $file,
        public readonly int $line,
        public string $severity,
    ) {
    }

    public function addSource(string $source, string $message, string $severity): void
    {
        if (!in_array($source, $this->sources, true)) {
            $this->sources[] = $source;
        }
        if ($message !== '' && !in_array($message, $this->messages, true)) {
            $this->messages[] = $message;
        }
        $this->severity = self::worst($this->severity, $severity);
    }

    public function addFix(string $rule, string $text, string $severity, ?string $blockedReason): void
    {
        if (!in_array('rector:' . $rule, $this->sources, true)) {
            $this->sources[] = 'rector:' . $rule;
        }
        foreach ($this->fixes as $existing) {
            if ($existing['rule'] === $rule && $existing['text'] === $text) {
                return;
            }
        }
        $this->fixes[] = ['text' => $text, 'rule' => $rule, 'fix' => $blockedReason === null, 'reason' => $blockedReason];
        $this->severity = self::worst($this->severity, $severity);
    }

    public function hasAutoFix(): bool
    {
        foreach ($this->fixes as $fix) {
            if ($fix['fix']) {
                return true;
            }
        }

        return false;
    }

    public static function worst(string $a, string $b): string
    {
        $rank = self::RANK;

        return ($rank[$a] ?? 0) >= ($rank[$b] ?? 0) ? $a : $b;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
            'severity' => $this->severity,
            'sources' => $this->sources,
            'messages' => $this->messages,
            'rector' => $this->fixes,
        ];
    }
}
