<?php

declare(strict_types=1);

namespace Php86Scan;

/**
 * Companion to Rector's Php4ConstructorRector.
 *
 * When `class Foo { function Foo() {} }` becomes `function __construct()`,
 * Rector only rewrites calls to `Foo()` inside the constructors it converts
 * itself. Calls by name elsewhere - typically in a child class that already
 * has a `__construct()`:
 *
 *     $this->Foo($row);   parent::Foo($row);   Foo::Foo($row);
 *
 * worked on PHP 8 before (Foo() was just a method) but are fatal errors after
 * the rename. This class finds them with the PHP tokenizer (so comments and
 * strings are ignored) and rewrites them to `\Foo::__construct($row)`, the
 * same form Rector uses. Only the call target changes, the arguments and
 * formatting stay as they are.
 */
final class Php4CallFixer
{
    /**
     * @param list<string> $skipPatterns fnmatch patterns of paths to ignore
     */
    public function __construct(private readonly array $skipPatterns)
    {
    }

    /**
     * @param list<string> $paths
     * @param list<string> $names class names whose PHP 4 constructor was/will be renamed
     * @return list<array{file:string, line:int, old:string, new:string}>
     */
    public function find(array $paths, array $names): array
    {
        if ($names === []) {
            return [];
        }
        $out = [];
        foreach ($this->files($paths) as $file) {
            foreach ($this->calls((string) file_get_contents($file), $names) as $call) {
                $out[] = ['file' => $file] + $call;
            }
        }

        return $out;
    }

    /**
     * Rewrite all calls in place.
     *
     * @param list<string> $paths
     * @param list<string> $names
     * @return list<array{file:string, line:int, old:string, new:string}> what was changed
     */
    public function apply(array $paths, array $names): array
    {
        $changed = [];
        foreach ($this->files($paths) as $file) {
            $code = (string) file_get_contents($file);
            $calls = $this->calls($code, $names);
            if ($calls === []) {
                continue;
            }
            // Replace from the end so earlier offsets stay valid.
            foreach (array_reverse($calls) as $call) {
                $code = substr_replace($code, $call['new'], $call['offset'], strlen($call['old']));
            }
            file_put_contents($file, $code);
            foreach ($calls as $call) {
                $changed[] = ['file' => $file] + $call;
            }
        }

        return $changed;
    }

    /**
     * @param list<string> $names
     * @return list<array{line:int, offset:int, old:string, new:string}>
     */
    private function calls(string $code, array $names): array
    {
        $lower = [];
        foreach ($names as $n) {
            $lower[strtolower($n)] = $n;
        }
        if (!preg_match('/' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)) . '/i', $code)) {
            return []; // fast path
        }

        // Keep only significant tokens, but remember their byte offsets.
        $tokens = [];
        $offset = 0;
        foreach (token_get_all($code) as $t) {
            $text = is_array($t) ? $t[1] : $t;
            $id = is_array($t) ? $t[0] : null;
            if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $tokens[] = ['id' => $id, 'text' => $text, 'offset' => $offset];
            }
            $offset += strlen($text);
        }

        $found = [];
        $count = count($tokens);
        for ($i = 0; $i + 3 < $count; $i++) {
            // $this -> Name (     |    parent :: Name (     |    Name :: Name (
            $a = $tokens[$i];
            $op = $tokens[$i + 1];
            $name = $tokens[$i + 2];
            $paren = $tokens[$i + 3];
            if ($paren['text'] !== '(' || $name['id'] !== T_STRING || !isset($lower[strtolower($name['text'])])) {
                continue;
            }
            $isThisCall = $a['id'] === T_VARIABLE && $a['text'] === '$this' && $op['id'] === T_OBJECT_OPERATOR;
            $isStaticCall = $op['id'] === T_DOUBLE_COLON && in_array($a['id'], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && (strcasecmp($a['text'], 'parent') === 0 || strcasecmp(ltrim($a['text'], '\\'), $name['text']) === 0);
            if (!$isThisCall && !$isStaticCall) {
                continue;
            }
            // Not a method declaration (function Name() ...)
            if ($i > 0 && $tokens[$i - 1]['id'] === T_FUNCTION) {
                continue;
            }
            $start = $a['offset'];
            $end = $name['offset'] + strlen($name['text']);
            $old = substr($code, $start, $end - $start);
            $found[] = [
                'line' => substr_count($code, "\n", 0, $start) + 1,
                'offset' => $start,
                'old' => $old,
                'new' => '\\' . $lower[strtolower($name['text'])] . '::__construct',
            ];
        }

        return $found;
    }

    /**
     * @param list<string> $paths
     * @return iterable<string>
     */
    private function files(array $paths): iterable
    {
        foreach ($paths as $path) {
            $it = is_dir($path)
                ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS))
                : [new \SplFileInfo($path)];
            foreach ($it as $file) {
                $p = $file->getPathname();
                if (!preg_match('/\.(php|inc|phtml|module|install)$/', $p)) {
                    continue;
                }
                foreach ($this->skipPatterns as $pattern) {
                    if (fnmatch($pattern, $p)) {
                        continue 2;
                    }
                }
                yield $p;
            }
        }
    }
}
