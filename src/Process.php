<?php

declare(strict_types=1);

namespace Php86Scan;

final class Process
{
    /**
     * Run a command without a shell. Returns [exitCode, stdout, stderr].
     *
     * @param list<string> $cmd
     * @param array<string, string> $env extra environment variables
     * @param string|null $cwd working directory (default: current)
     * @return array{0:int,1:string,2:string}
     */
    public static function run(array $cmd, array $env = [], ?string $cwd = null): array
    {
        $fullEnv = array_merge(getenv(), ['XDEBUG_MODE' => 'off'], $env);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $fullEnv);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Cannot start: ' . implode(' ', $cmd));
        }

        // Read both pipes without dead-locking on large outputs.
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = $stderr = '';
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = (string) fread($pipe, 65536);
                $pipe === $pipes[1] ? $stdout .= $chunk : $stderr .= $chunk;
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $stdout, $stderr];
    }
}
