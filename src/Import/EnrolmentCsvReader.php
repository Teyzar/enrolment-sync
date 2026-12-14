<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\StreamingCsvReader;
use EnrolmentSync\Time\AucklandTimestampParser;
use Generator;

/**
 * Streams enrolment CSV records and applies row-level validation only.
 *
 * duplicate_in_file, stale_source, and role_conflict_in_file are intentionally
 * not decided here. Those rules can reclassify an earlier row after a later
 * row is seen, so they need a second pass over staged rows rather than a
 * whole-file map kept in PHP memory.
 */
final readonly class EnrolmentCsvReader
{
    private StreamingCsvReader $csv;

    private RowValidator $validator;

    public function __construct(?StreamingCsvReader $csv = null, ?RowValidator $validator = null)
    {
        $this->csv = $csv ?? new StreamingCsvReader(EnrolmentColumns::REQUIRED);
        $this->validator = $validator ?? new RowValidator(new AucklandTimestampParser());
    }

    /**
     * @return Generator<ValidatedRow|RejectedRow>
     */
    public function read(string $path): Generator
    {
        foreach ($this->csv->read($path) as $row) {
            yield $this->validator->validate($row);
        }
    }
}
