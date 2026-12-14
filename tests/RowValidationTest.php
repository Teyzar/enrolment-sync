<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Import\EnrolmentCsvReader;
use EnrolmentSync\Import\RejectedRow;
use EnrolmentSync\Import\ValidatedRow;
use EnrolmentSync\Import\ValidationReason;
use EnrolmentSync\Tests\Support\CsvFixture;
use Normalizer;
use PHPUnit\Framework\TestCase;

final class RowValidationTest extends TestCase
{
    public function testValidRowNormalizesEmailNameCourseRoleStatusAndUtcTimes(): void
    {
        $row = $this->onlyRow([
            'email' => ' USER15@EXAMPLE.COM ',
            'first_name' => '  Linh   Ann ',
            'last_name' => "  O'Brien  ",
            'course_code' => ' phy210 ',
            'role' => 'Teacher',
            'status' => 'Suspended',
        ]);

        self::assertInstanceOf(ValidatedRow::class, $row);
        self::assertSame(1, $row->line);
        self::assertSame('user15@example.com', $row->email);
        self::assertSame('Linh Ann', $row->firstName);
        self::assertSame("O'Brien", $row->lastName);
        self::assertSame('PHY210', $row->courseCode);
        self::assertSame('teacher', $row->role);
        self::assertSame('suspended', $row->status);
        self::assertSame(0, $row->startsAt->getOffset());
        self::assertSame('2026-03-10T20:00:00Z', $row->startsAt->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-11-11T04:00:00Z', $row->endsAt->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-02-10T19:00:00Z', $row->sourceUpdatedAt->format('Y-m-d\TH:i:s\Z'));
    }

    public function testDisplayNamesAreStoredInUnicodeNfc(): void
    {
        $row = $this->onlyRow([
            'first_name' => "e\u{0301}",
        ]);

        self::assertInstanceOf(ValidatedRow::class, $row);
        self::assertSame("\u{00E9}", $row->firstName);
        self::assertTrue(Normalizer::isNormalized($row->firstName, Normalizer::FORM_C));
    }

    public function testInvalidEmailSkipsBeforeOtherProblems(): void
    {
        $row = $this->onlyRow([
            'email' => 'john@example.com@example.com',
            'last_name' => '',
            'starts_at' => 'not-a-date',
        ]);

        $this->assertSkipped($row, ValidationReason::InvalidEmail);
    }

    public function testEmptyEmailIsAMissingField(): void
    {
        $row = $this->onlyRow(['email' => '   ']);

        $this->assertSkipped($row, ValidationReason::MissingField);
    }

    public function testMissingFieldSkipsBeforeABadDate(): void
    {
        $row = $this->onlyRow([
            'last_name' => '',
            'ends_at' => 'not-a-date',
        ]);

        $this->assertSkipped($row, ValidationReason::MissingField);
    }

    public function testRoleAndStatusOutsideTheAllowedSetAreMissingFields(): void
    {
        $this->assertSkipped($this->onlyRow(['role' => 'admin']), ValidationReason::MissingField);
        $this->assertSkipped($this->onlyRow(['status' => 'paused']), ValidationReason::MissingField);
        $this->assertSkipped($this->onlyRow(['role' => '']), ValidationReason::MissingField);
    }

    public function testUnparseableAndOffsetTimestampsAreBadDates(): void
    {
        $this->assertSkipped($this->onlyRow(['starts_at' => '2026-02-31T10:00:00']), ValidationReason::BadDate);
        $this->assertSkipped($this->onlyRow(['ends_at' => '2026-11-11T17:00:00+13:00']), ValidationReason::BadDate);
        $this->assertSkipped($this->onlyRow(['source_updated_at' => '2026-09-27T02:30:00']), ValidationReason::BadDate);
    }

    public function testEndBeforeStartIsSkippedAfterDatesParse(): void
    {
        $row = $this->onlyRow([
            'starts_at' => '2026-11-11T17:00:00',
            'ends_at' => '2026-03-11T09:00:00',
        ]);

        $this->assertSkipped($row, ValidationReason::EndsBeforeStart);
    }

    public function testAShortRecordIsAMissingField(): void
    {
        $path = CsvFixture::write(implode(',', EnrolmentColumns::REQUIRED) . "\nuser@example.com,Linh\n");

        try {
            $rows = iterator_to_array((new EnrolmentCsvReader())->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        $this->assertSkipped($rows[0], ValidationReason::MissingField);
    }

    public function testEqualStartAndEndIsValid(): void
    {
        $row = $this->onlyRow([
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-03-11T09:00:00',
        ]);

        self::assertInstanceOf(ValidatedRow::class, $row);
    }

    public function testRepeatedRowsStayValidForALaterDuplicatePass(): void
    {
        $path = CsvFixture::fromRows(EnrolmentColumns::REQUIRED, [
            $this->defaults(),
            $this->defaults(),
        ]);

        try {
            $rows = iterator_to_array((new EnrolmentCsvReader())->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertCount(2, $rows);
        self::assertInstanceOf(ValidatedRow::class, $rows[0]);
        self::assertInstanceOf(ValidatedRow::class, $rows[1]);
        self::assertSame(1, $rows[0]->line);
        self::assertSame(2, $rows[1]->line);
    }

    public function testDifferentRolesOnTheSameCourseStayValidForALaterConflictPass(): void
    {
        $assistant = $this->defaults();
        $assistant['role'] = 'assistant';
        $teacher = $this->defaults();
        $teacher['email'] = 'USER@EXAMPLE.COM';
        $teacher['role'] = 'teacher';
        $teacher['source_updated_at'] = '2026-02-01T08:00:00';

        $path = CsvFixture::fromRows(EnrolmentColumns::REQUIRED, [$assistant, $teacher]);

        try {
            $rows = iterator_to_array((new EnrolmentCsvReader())->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertInstanceOf(ValidatedRow::class, $rows[0]);
        self::assertInstanceOf(ValidatedRow::class, $rows[1]);
        self::assertSame('user@example.com', $rows[0]->email);
        self::assertSame('user@example.com', $rows[1]->email);
        self::assertSame('assistant', $rows[0]->role);
        self::assertSame('teacher', $rows[1]->role);
    }

    /**
     * @param array<string, string> $overrides
     */
    private function onlyRow(array $overrides): ValidatedRow|RejectedRow
    {
        $path = CsvFixture::fromRows(EnrolmentColumns::REQUIRED, [
            array_merge($this->defaults(), $overrides),
        ]);

        try {
            $rows = iterator_to_array((new EnrolmentCsvReader())->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function assertSkipped(ValidatedRow|RejectedRow $row, ValidationReason $reason): void
    {
        self::assertInstanceOf(RejectedRow::class, $row);
        self::assertSame('skip', $row->action());
        self::assertSame($reason, $row->reason);
        self::assertSame(1, $row->line);
    }

    /**
     * @return array<string, string>
     */
    private function defaults(): array
    {
        return [
            'email' => 'user@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ];
    }
}
