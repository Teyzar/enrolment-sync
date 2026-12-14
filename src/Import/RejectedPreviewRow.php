<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A skip or conflict row together with the CSV cells that produced it.
 */
final readonly class RejectedPreviewRow
{
    /**
     * @param array<string, string> $columns
     */
    public function __construct(
        public int $line,
        public PreviewAction $action,
        public PreviewReason $reason,
        public array $columns,
    ) {
    }
}
