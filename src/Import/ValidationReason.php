<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

enum ValidationReason: string
{
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
}
