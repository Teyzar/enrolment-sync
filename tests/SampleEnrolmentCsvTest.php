<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Import\EnrolmentCsvReader;
use EnrolmentSync\Import\RejectedRow;
use EnrolmentSync\Import\ValidatedRow;
use EnrolmentSync\Import\ValidationReason;
use PHPUnit\Framework\TestCase;

final class SampleEnrolmentCsvTest extends TestCase
{
    public function testSampleFileValidatesKnownRowsAndLeavesConflictsUnclassified(): void
    {
        $validated = 0;
        $rejected = 0;
        $byLine = [];

        foreach ((new EnrolmentCsvReader())->read($this->samplePath()) as $row) {
            $byLine[$row->line] = $row;
            if ($row instanceof RejectedRow) {
                $rejected++;
                continue;
            }

            $validated++;
        }

        self::assertCount(36, $byLine);
        self::assertSame(34, $validated);
        self::assertSame(2, $rejected);

        $invalidEmail = $byLine[5];
        self::assertInstanceOf(RejectedRow::class, $invalidEmail);
        self::assertSame('skip', $invalidEmail->action());
        self::assertSame(ValidationReason::InvalidEmail, $invalidEmail->reason);

        $missingLastName = $byLine[10];
        self::assertInstanceOf(RejectedRow::class, $missingLastName);
        self::assertSame(ValidationReason::MissingField, $missingLastName->reason);

        $apostrophe = $byLine[13];
        self::assertInstanceOf(ValidatedRow::class, $apostrophe);
        self::assertSame("O'Brien", $apostrophe->lastName);

        $assistant = $byLine[15];
        $teacher = $byLine[16];
        self::assertInstanceOf(ValidatedRow::class, $assistant);
        self::assertInstanceOf(ValidatedRow::class, $teacher);
        self::assertSame('user15@example.com', $assistant->email);
        self::assertSame('user15@example.com', $teacher->email);
        self::assertSame('John', $assistant->firstName);
        self::assertSame('Doe', $assistant->lastName);
        self::assertSame('assistant', $assistant->role);
        self::assertSame('ENG120', $assistant->courseCode);
        self::assertSame('Wiremu', $teacher->firstName);
        self::assertSame('Garcia', $teacher->lastName);
        self::assertSame('teacher', $teacher->role);
        self::assertSame('2026-02-13T19:00:00Z', $assistant->sourceUpdatedAt->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-02-10T19:00:00Z', $teacher->sourceUpdatedAt->format('Y-m-d\TH:i:s\Z'));

        $withNotes = $byLine[20];
        self::assertInstanceOf(ValidatedRow::class, $withNotes);
        self::assertSame('user20@example.com', $withNotes->email);
        self::assertSame('suspended', $withNotes->status);
    }

    private function samplePath(): string
    {
        return dirname(__DIR__) . '/sample/enrolments_sample.csv';
    }
}
