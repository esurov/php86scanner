<?php

declare(strict_types=1);

namespace Php86Scan;

/**
 * Applies a Rector diff to the original file with the smallest possible
 * textual change.
 *
 * Rector's printer preserves formatting of untouched nodes, but when it
 * rebuilds a node (e.g. `while (list() = each())` -> `foreach`) the whole
 * node is reprinted: blank lines inside it vanish, tabs become spaces and
 * CRLF files get LF lines. For each hunk this class aligns the old and new
 * lines on their whitespace-free content and then
 *   - keeps the ORIGINAL bytes of every line whose content did not change,
 *   - keeps blank lines Rector dropped, and drops blank lines it added,
 *   - keeps the original line if Rector only appended a comment that it
 *     moved from a removed statement,
 *   - writes genuinely new lines with the file's own indentation (tabs or
 *     spaces) and line ending.
 */
final class MinimalPatcher
{
    /**
     * @return array{content: string, diff: string}|null null if the diff does
     *         not match the file (caller should fall back to Rector itself)
     */
    public static function patch(string $original, string $rectorDiff): ?array
    {
        $lines = preg_split('/(?<=\n)/', $original, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $crlf = substr_count($original, "\r\n");
        $eol = $crlf > 0 && $crlf >= substr_count($original, "\n") / 2 ? "\r\n" : "\n";
        $tabs = preg_match_all('/^\t/m', $original) > preg_match_all('/^ {2,}\S/m', $original);

        $hunks = self::parseHunks($rectorDiff);
        if ($hunks === []) {
            return null;
        }

        $out = [];
        $diff = [];
        $pos = 0;      // next original line index (0-based) not yet copied
        $delta = 0;    // new line count - old line count so far
        foreach ($hunks as $h) {
            $start = $h['oldStart'] - 1;
            $oldSeg = array_slice($lines, $start, count($h['old']));
            if ($start < $pos || count($oldSeg) !== count($h['old'])) {
                return null;
            }
            foreach ($h['old'] as $i => $expected) {
                if (self::norm($oldSeg[$i]) !== self::norm($expected)) {
                    return null; // file changed since the dry-run
                }
            }

            for (; $pos < $start; $pos++) {
                $out[] = $lines[$pos];
            }

            [$newSeg, $ops] = self::minimize($oldSeg, $h['new'], $eol, $tabs);
            foreach ($newSeg as $l) {
                $out[] = $l;
            }
            $pos = $start + count($oldSeg);

            if (array_filter($ops, static fn (array $o): bool => $o[0] !== ' ') !== []) {
                $diff[] = sprintf('@@ -%d,%d +%d,%d @@', $start + 1, count($oldSeg), $start + 1 + $delta, count($newSeg));
                foreach ($ops as [$op, $text]) {
                    $diff[] = $op . rtrim($text, "\r\n");
                }
            }
            $delta += count($newSeg) - count($oldSeg);
        }
        for ($n = count($lines); $pos < $n; $pos++) {
            $out[] = $lines[$pos];
        }

        $content = implode('', $out);
        // Keep "no newline at end of file" as it was.
        if ($original !== '' && !str_ends_with($original, "\n") && str_ends_with($content, $eol)) {
            $content = substr($content, 0, -strlen($eol));
        }

        return ['content' => $content, 'diff' => implode("\n", $diff) . "\n"];
    }

    /**
     * @param list<string> $old original lines incl. EOL
     * @param list<string> $new Rector's lines (no EOL)
     * @return array{0: list<string>, 1: list<array{0:string,1:string}>} new lines incl. EOL, diff ops
     */
    private static function minimize(array $old, array $new, string $eol, bool $tabs): array
    {
        $a = array_map([self::class, 'norm'], $old);
        $b = array_map([self::class, 'norm'], $new);
        $n = count($a);
        $m = count($b);

        // LCS table (hunks are small)
        $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $L[$i][$j] = $a[$i] === $b[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
            }
        }

        $result = [];
        $ops = [];
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $result[] = $old[$i];                     // unchanged content: original bytes
                $ops[] = [' ', $old[$i]];
                $i++;
                $j++;
            } elseif ($j < $m && ($i >= $n || $L[$i][$j + 1] > $L[$i + 1][$j])) {
                // insertion (deletions win ties, so "-" lines come before "+" lines)
                $text = $new[$j++];
                if (trim($text) === '') {
                    continue;                             // Rector added a blank line: drop it
                }
                $line = self::adapt($text, $eol, $tabs);
                $result[] = $line;
                $ops[] = ['+', $line];
            } else {
                if (trim($old[$i]) === '') {              // Rector dropped a blank line: keep it
                    $result[] = $old[$i];
                    $ops[] = [' ', $old[$i]];
                } else {
                    $ops[] = ['-', $old[$i]];
                }
                $i++;
            }
        }

        return self::undoMovedComments($result, $ops);
    }

    /**
     * Rector moves the trailing comment of a removed statement onto the
     * previous line ("$ch = curl_init();  // comment"). If a "+" line equals a
     * "-" line plus an appended comment, keep the original line instead.
     *
     * @param list<string> $result
     * @param list<array{0:string,1:string}> $ops
     * @return array{0: list<string>, 1: list<array{0:string,1:string}>}
     */
    private static function undoMovedComments(array $result, array $ops): array
    {
        $removed = [];
        foreach ($ops as $k => [$op, $text]) {
            if ($op === '-') {
                $removed[self::norm($text)] = $k;
            }
        }
        foreach ($ops as $k => [$op, $text]) {
            if ($op !== '+') {
                continue;
            }
            $withoutComment = preg_replace('~\s*(//|#)[^\'"]*$~', '', rtrim($text, "\r\n"));
            $key = self::norm((string) $withoutComment);
            if ($withoutComment !== rtrim($text, "\r\n") && isset($removed[$key])) {
                $origIdx = $removed[$key];
                $original = $ops[$origIdx][1];
                $ops[$origIdx] = [' ', $original];
                unset($ops[$k]);
                $idx = array_search($text, $result, true);
                if ($idx !== false) {
                    $result[$idx] = $original;
                }
                unset($removed[$key]);
            }
        }
        $ops = array_values($ops);
        // Rebuild result in op order so line positions stay correct.
        $result = [];
        foreach ($ops as [$op, $text]) {
            if ($op !== '-') {
                $result[] = $text;
            }
        }

        return [$result, $ops];
    }

    private static function adapt(string $line, string $eol, bool $tabs): string
    {
        $line = rtrim($line, "\r\n");
        if ($tabs && preg_match('/^( +)(.*)$/s', $line, $m)) {
            $line = str_repeat("\t", intdiv(strlen($m[1]), 4)) . str_repeat(' ', strlen($m[1]) % 4) . $m[2];
        }

        return $line . $eol;
    }

    private static function norm(string $line): string
    {
        return (string) preg_replace('/\s+/', '', $line);
    }

    /**
     * @return list<array{oldStart:int, old:list<string>, new:list<string>}>
     */
    private static function parseHunks(string $diff): array
    {
        $hunks = [];
        $cur = null;
        $oldLeft = $newLeft = 0;
        foreach (explode("\n", $diff) as $l) {
            if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $l, $m)) {
                if ($cur !== null) {
                    $hunks[] = $cur;
                }
                $oldLeft = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 1;
                $newLeft = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 1;
                // "-N,0" = pure insertion after line N
                $cur = ['oldStart' => (int) $m[1] + ($oldLeft === 0 ? 1 : 0), 'old' => [], 'new' => []];
                continue;
            }
            if ($cur === null || ($oldLeft <= 0 && $newLeft <= 0) || str_starts_with($l, '\\')) {
                continue;
            }
            $prefix = $l === '' ? ' ' : $l[0];
            $text = rtrim(substr($l, 1), "\r");
            if ($prefix === ' ') {
                $cur['old'][] = $text;
                $cur['new'][] = $text;
                $oldLeft--;
                $newLeft--;
            } elseif ($prefix === '-') {
                $cur['old'][] = $text;
                $oldLeft--;
            } elseif ($prefix === '+') {
                $cur['new'][] = $text;
                $newLeft--;
            }
        }
        if ($cur !== null) {
            $hunks[] = $cur;
        }

        return $hunks;
    }
}
