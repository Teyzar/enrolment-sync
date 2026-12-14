<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class RejectedRow
{
    /**
     * @param array<string, string> $columns Original CSV cells, before normalisation.
     */
    public function __construct(
        public int $line,
        public ValidationReason $reason,
        public array $columns,
    ) {
    }

    public function action(): string
    {
        return 'skip';
    }
}
