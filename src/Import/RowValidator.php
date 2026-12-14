<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Time\AucklandTimestampParser;
use Normalizer;

/**
 * Row-level checks, in brief order: invalid email, missing field, bad date,
 * then ends before start. A failing row is skip and is not classified further.
 */
final readonly class RowValidator
{
    private const string EMAIL = '/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9]'
        . '(?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?'
        . '(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)+$/';

    /**
     * @var list<string>
     */
    private const array ROLES = ['student', 'teacher', 'assistant'];

    /**
     * @var list<string>
     */
    private const array STATUSES = ['active', 'suspended'];

    public function __construct(private AucklandTimestampParser $timestamps)
    {
    }

    public function validate(CsvRow $row): ValidatedRow|RejectedRow
    {
        $email = $this->raw($row, 'email');
        if ($email !== '' && preg_match(self::EMAIL, $email) !== 1) {
            return $this->reject($row, ValidationReason::InvalidEmail);
        }

        $firstName = $this->normalizeName($this->raw($row, 'first_name'));
        $lastName = $this->normalizeName($this->raw($row, 'last_name'));
        $courseCode = $this->raw($row, 'course_code');
        $role = $this->canonical($this->raw($row, 'role'), self::ROLES);
        $status = $this->canonical($this->raw($row, 'status'), self::STATUSES);
        $startsRaw = $this->raw($row, 'starts_at');
        $endsRaw = $this->raw($row, 'ends_at');
        $sourceRaw = $this->raw($row, 'source_updated_at');

        if (
            $email === ''
            || $firstName === ''
            || $lastName === ''
            || $courseCode === ''
            || $role === null
            || $status === null
            || $startsRaw === ''
            || $endsRaw === ''
            || $sourceRaw === ''
        ) {
            return $this->reject($row, ValidationReason::MissingField);
        }

        $startsAt = $this->timestamps->parse($startsRaw);
        $endsAt = $this->timestamps->parse($endsRaw);
        $sourceUpdatedAt = $this->timestamps->parse($sourceRaw);
        if ($startsAt === null || $endsAt === null || $sourceUpdatedAt === null) {
            return $this->reject($row, ValidationReason::BadDate);
        }

        if ($endsAt < $startsAt) {
            return $this->reject($row, ValidationReason::EndsBeforeStart);
        }

        return new ValidatedRow(
            line: $row->line,
            email: strtolower($email),
            firstName: $firstName,
            lastName: $lastName,
            courseCode: mb_strtoupper($courseCode, 'UTF-8'),
            role: $role,
            startsAt: $startsAt,
            endsAt: $endsAt,
            status: $status,
            sourceUpdatedAt: $sourceUpdatedAt,
            sourceColumns: $row->columns,
        );
    }

    private function reject(CsvRow $row, ValidationReason $reason): RejectedRow
    {
        return new RejectedRow($row->line, $reason, $row->columns);
    }

    private function raw(CsvRow $row, string $column): string
    {
        return trim($row->columns[$column] ?? '');
    }

    private function normalizeName(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);
        if (!is_string($normalized)) {
            $normalized = $value;
        }

        $collapsed = preg_replace('/\s+/u', ' ', $normalized);

        return $collapsed === null ? $normalized : $collapsed;
    }

    /**
     * @param list<string> $allowed
     */
    private function canonical(string $value, array $allowed): ?string
    {
        $value = strtolower($value);
        if (!in_array($value, $allowed, true)) {
            return null;
        }

        return $value;
    }
}
