<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Csv\CsvFileException;
use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Csv\InvalidCsvHeaderException;
use EnrolmentSync\Csv\StreamingCsvReader;
use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\TestCase;

final class StreamingCsvReaderTest extends TestCase
{
    private const array HEADERS = [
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

    public function testDataRowNumbersStartAtOneAndIgnoreTheHeader(): void
    {
        $path = CsvFixture::fromRows(self::HEADERS, [
            $this->person('one@example.com'),
            $this->person('two@example.com'),
        ]);

        try {
            $lines = [];
            foreach ($this->reader()->read($path) as $row) {
                $lines[] = [$row->line, $row->columns['email']];
            }
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame([
            [1, 'one@example.com'],
            [2, 'two@example.com'],
        ], $lines);
    }

    public function testBlankRecordsKeepTheirDataRowNumber(): void
    {
        $header = implode(',', self::HEADERS);
        $person = implode(',', $this->person('user@example.com'));
        $path = CsvFixture::write($header . "\n" . $person . "\n\n" . $person . "\n");

        try {
            $rows = [];
            foreach ($this->reader()->read($path) as $row) {
                $rows[] = [$row->line, $row->columns['email']];
            }
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame([
            [1, 'user@example.com'],
            [2, ''],
            [3, 'user@example.com'],
        ], $rows);
    }

    public function testUnknownColumnsAreIgnoredIncludingQuotedCommas(): void
    {
        $headers = array_merge(self::HEADERS, ['notes']);
        $row = $this->person('user20@example.com');
        $row['notes'] = 'Transferred from campus B, confirm with registrar';
        $path = CsvFixture::fromRows($headers, [$row]);

        try {
            $rows = iterator_to_array($this->reader()->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('notes', $rows[0]->columns);
        self::assertSame('user20@example.com', $rows[0]->columns['email']);
    }

    public function testHeadersMatchByNameRegardlessOfOrderAndCase(): void
    {
        $headers = [
            'notes',
            'STATUS',
            'source_updated_at',
            'ENDS_AT',
            'starts_at',
            'Role',
            'course_code',
            'last_name',
            'first_name',
            'Email',
        ];
        $path = CsvFixture::fromRows($headers, [[
            'notes' => 'ignore me',
            'STATUS' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
            'ENDS_AT' => '2026-11-11T17:00:00',
            'starts_at' => '2026-03-11T09:00:00',
            'Role' => 'student',
            'course_code' => 'PHY210',
            'last_name' => 'Nakamura',
            'first_name' => 'Linh',
            'Email' => 'user@example.com',
        ]]);

        try {
            $rows = iterator_to_array($this->reader()->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame('user@example.com', $rows[0]->columns['email']);
        self::assertSame('2026-02-11T08:00:00', $rows[0]->columns['source_updated_at']);
        self::assertSame('active', $rows[0]->columns['status']);
        self::assertArrayNotHasKey('notes', $rows[0]->columns);
    }

    public function testByteOrderMarkOnTheFirstHeaderIsIgnored(): void
    {
        $header = "\xEF\xBB\xBF" . implode(',', self::HEADERS);
        $person = implode(',', $this->person('user@example.com'));
        $path = CsvFixture::write($header . "\r\n" . $person . "\r\n");

        try {
            $rows = iterator_to_array($this->reader()->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame('user@example.com', $rows[0]->columns['email']);
    }

    public function testMissingRequiredHeaderNamesTheColumn(): void
    {
        $headers = array_values(array_filter(
            self::HEADERS,
            static fn (string $header): bool => $header !== 'course_code',
        ));
        $path = CsvFixture::fromRows($headers, [[]]);

        try {
            $this->expectException(InvalidCsvHeaderException::class);
            $this->expectExceptionMessage('course_code');
            iterator_to_array($this->reader()->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }
    }

    public function testDuplicateRequiredHeaderIsRejected(): void
    {
        $headers = array_merge(self::HEADERS, ['email']);
        $path = CsvFixture::fromRows($headers, [[]]);

        try {
            $this->expectException(InvalidCsvHeaderException::class);
            $this->expectExceptionMessage('Duplicate CSV column "email"');
            iterator_to_array($this->reader()->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }
    }

    public function testEmptyFileHasNoHeader(): void
    {
        $path = CsvFixture::write('');

        try {
            $this->expectException(InvalidCsvHeaderException::class);
            $this->expectExceptionMessage('CSV header is missing.');
            iterator_to_array($this->reader()->read($path), false);
        } finally {
            CsvFixture::remove($path);
        }
    }

    public function testMissingFileIsReported(): void
    {
        $this->expectException(CsvFileException::class);
        $this->expectExceptionMessage('Unable to read CSV file');
        iterator_to_array($this->reader()->read(dirname(__DIR__) . '/var/does-not-exist.csv'), false);
    }

    public function testReadResultIsASingleRowAtATime(): void
    {
        $path = CsvFixture::fromRows(self::HEADERS, [$this->person('user@example.com')]);

        try {
            $generator = $this->reader()->read($path);
            self::assertInstanceOf(\Generator::class, $generator);
            $row = $generator->current();
            self::assertInstanceOf(CsvRow::class, $row);
            self::assertSame(1, $row->line);
        } finally {
            CsvFixture::remove($path);
        }
    }

    private function reader(): StreamingCsvReader
    {
        return new StreamingCsvReader(EnrolmentColumns::REQUIRED);
    }

    /**
     * @return array<string, string>
     */
    private function person(string $email): array
    {
        return [
            'email' => $email,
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
