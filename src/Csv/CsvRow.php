<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

final readonly class CsvRow
{
    /**
     * @param array<string, string> $columns Required columns only. Unknown columns are omitted.
     */
    public function __construct(
        public int $line,
        public array $columns,
    ) {
    }
}
