<?php

declare(strict_types=1);

namespace Php86Scan;

/**
 * Wraps config/rules.php and decides which entries are used for scanning
 * and which may be applied by `fix`.
 */
final class Catalog
{
    /** @var array<int, array<string, mixed>> */
    private array $entries;

    public function __construct(string $rulesFile)
    {
        $this->entries = require $rulesFile;
    }

    /** @return list<int> catalog indexes used to DETECT issues */
    public function scanIndexes(bool $withOptIn, string $fromVersion): array
    {
        $out = [];
        foreach ($this->entries as $i => $entry) {
            if (!class_exists($entry['rule'])) {
                continue;
            }
            // Silent behaviour change that already happened on the current version.
            if (($entry['silent'] ?? false) && version_compare($fromVersion, $entry['since'], '>=')) {
                continue;
            }
            if (($entry['opt_in'] ?? false) && !$withOptIn) {
                continue;
            }
            $out[] = $i;
        }

        return $out;
    }

    /** @return list<int> catalog indexes that `fix` is allowed to APPLY */
    public function fixIndexes(bool $withOptIn, string $fromVersion): array
    {
        return array_values(array_filter(
            $this->scanIndexes($withOptIn, $fromVersion),
            fn (int $i): bool => $this->fixBlockedReason($i, $fromVersion) === null,
        ));
    }

    public function fixBlockedReason(int $index, string $fromVersion): ?string
    {
        $entry = $this->entries[$index];
        if (($entry['fix'] ?? true) === false) {
            return 'rewrite is not behaviour-preserving, fix manually';
        }
        $requires = $entry['requires'] ?? null;
        if ($requires !== null && version_compare($fromVersion, $requires, '<')) {
            return sprintf('fix needs PHP >= %s, project runs on %s (use --from to change)', $requires, $fromVersion);
        }

        return null;
    }

    /**
     * Find the catalog entry for a Rector rule class that fired on a given line.
     * The same rule class can appear several times with different configuration
     * (e.g. RenameFunctionRector), so we match the config "needles" (old function
     * names, constants, ...) against the source line.
     *
     * @return array{0:int,1:array<string,mixed>}|null
     */
    public function match(string $ruleClass, string $sourceLine): ?array
    {
        $candidates = [];
        foreach ($this->entries as $i => $entry) {
            if ($entry['rule'] === $ruleClass) {
                $candidates[$i] = $entry;
            }
        }
        if ($candidates === []) {
            return null;
        }
        if (count($candidates) > 1) {
            foreach ($candidates as $i => $entry) {
                foreach (self::needles($entry['config'] ?? []) as $needle) {
                    if ($needle !== '' && preg_match('/(?<![\w$])' . preg_quote($needle, '/') . '(?!\w)/i', $sourceLine)) {
                        return [$i, $entry];
                    }
                }
            }
        }
        $first = array_key_first($candidates);

        return [$first, $candidates[$first]];
    }

    /** @return list<string> */
    private static function needles(array $config): array
    {
        $needles = [];
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $needles[] = $key;
            } elseif (is_string($value)) {
                $needles[] = $value;
            } elseif (is_object($value)) {
                foreach (['getFunction', 'getOldMethod', 'getOldConstant'] as $getter) {
                    if (method_exists($value, $getter)) {
                        $needles[] = (string) $value->{$getter}();
                    }
                }
                if ($value instanceof \Rector\Renaming\ValueObject\RenameCast) {
                    $needles[] = match ($value->getFromCastKind()) {
                        \PhpParser\Node\Expr\Cast\Int_::KIND_INTEGER => 'integer',
                        \PhpParser\Node\Expr\Cast\Bool_::KIND_BOOLEAN => 'boolean',
                        \PhpParser\Node\Expr\Cast\Double::KIND_DOUBLE => 'double',
                        \PhpParser\Node\Expr\Cast\Double::KIND_REAL => 'real',
                        \PhpParser\Node\Expr\Cast\String_::KIND_BINARY => 'binary',
                        default => '',
                    };
                }
            }
        }

        return $needles;
    }
}
