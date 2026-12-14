<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Import\EnrolmentCsvReader;
use EnrolmentSync\Import\ValidatedRow;
use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\TestCase;

final class StreamingMemoryTest extends TestCase
{
    public function testALargeFileIsValidatedWithoutRetainingEveryRow(): void
    {
        $previousLimit = ini_set('memory_limit', '128M');
        $path = CsvFixture::allocate();
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);

        $rows = 200000;
        $header = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';
        fwrite($handle, $header . "\n");
        for ($i = 1; $i <= $rows; $i++) {
            fwrite($handle, sprintf(
                "user%d@example.com,Linh,Nakamura,PHY210,student,%s,%s,active,%s,note\n",
                $i,
                '2026-03-11T09:00:00',
                '2026-11-11T17:00:00',
                '2026-02-11T08:00:00',
            ));
        }
        fclose($handle);

        $peakBefore = memory_get_peak_usage(true);
        $validated = 0;
        $firstLine = null;
        $lastLine = null;

        try {
            foreach ((new EnrolmentCsvReader())->read($path) as $row) {
                if (!$row instanceof ValidatedRow) {
                    self::fail('Row ' . $row->line . ' failed row validation.');
                }

                $validated++;
                $firstLine ??= $row->line;
                $lastLine = $row->line;
            }
        } finally {
            CsvFixture::remove($path);
            if (is_string($previousLimit)) {
                ini_set('memory_limit', $previousLimit);
            }
        }

        self::assertSame($rows, $validated);
        self::assertSame(1, $firstLine);
        self::assertSame($rows, $lastLine);
        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $peakBefore);
    }
}
