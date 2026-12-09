<?php

declare(strict_types=1);

namespace Php86Scan;

final class Output
{
    /** @var resource */
    private $stream;

    /** @param resource|null $stream where report lines go (default STDOUT) */
    public function __construct(
        public readonly bool $color,
        private readonly bool $quiet = false,
        $stream = null,
    ) {
        $this->stream = $stream ?? STDOUT;
    }

    public function line(string $text = ''): void
    {
        fwrite($this->stream, $text . PHP_EOL);
    }

    /** Progress messages go to STDERR so `--format=json > report.json` stays clean. */
    public function status(string $text): void
    {
        if (!$this->quiet) {
            fwrite(STDERR, $this->paint($text, '2') . PHP_EOL);
        }
    }

    public function warn(string $text): void
    {
        fwrite(STDERR, $this->paint('WARNING: ' . $text, '33') . PHP_EOL);
    }

    public function paint(string $text, string $code): string
    {
        return $this->color ? "\033[{$code}m{$text}\033[0m" : $text;
    }
}
