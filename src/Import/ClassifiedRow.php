<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ClassifiedRow
{
    public function __construct(
        public int $line,
        public PreviewAction $action,
        public PreviewReason $reason,
    ) {
    }
}
