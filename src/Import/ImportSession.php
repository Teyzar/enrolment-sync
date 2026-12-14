<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ImportSession
{
    public function __construct(public string $id)
    {
    }
}
