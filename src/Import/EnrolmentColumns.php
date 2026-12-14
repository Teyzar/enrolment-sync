<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class EnrolmentColumns
{
    /**
     * @var list<string>
     */
    public const array REQUIRED = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];
}
