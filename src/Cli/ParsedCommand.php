<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

final readonly class ParsedCommand
{
    public function __construct(
        public string $name,
        public ?string $file = null,
        public bool $dryRun = false,
        public string $format = 'text',
    ) {
    }
}
