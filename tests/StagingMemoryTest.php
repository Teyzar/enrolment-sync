<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\TestCase;

final class StagingMemoryTest extends TestCase
{
    public function testTwoHundredThousandRowsClassifyUnderTheMemoryLimit(): void
    {
        $path = CsvFixture::allocate();
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);

        fwrite(
            $handle,
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n",
        );
        for ($i = 1; $i <= 200000; $i++) {
            fwrite($handle, sprintf(
                "user%d@example.com,Linh,Nakamura,PHY210,student,%s,%s,active,%s\n",
                $i,
                '2026-03-11T09:00:00',
                '2026-11-11T17:00:00',
                '2026-02-11T08:00:00',
            ));
        }
        fclose($handle);

        $command = escapeshellarg(PHP_BINARY)
            . ' -d memory_limit=128M '
            . escapeshellarg(dirname(__DIR__) . '/tests/Support/run-classification-peak.php')
            . ' '
            . escapeshellarg($path);
        $output = [];
        $exitCode = 1;
        exec($command . ' 2>&1', $output, $exitCode);
        CsvFixture::remove($path);

        $text = implode("\n", $output);
        self::assertSame(0, $exitCode, $text);
        self::assertSame(
            1,
            preg_match('/creates=(\d+) total=(\d+) peak_bytes=(\d+)/', $text, $matches),
            $text,
        );
        self::assertSame('200000', $matches[1]);
        self::assertSame('200000', $matches[2]);
        $peak = (int) $matches[3];
        file_put_contents(dirname(__DIR__) . '/var/classification-peak.txt', (string) $peak);
        self::assertLessThan(128 * 1024 * 1024, $peak, 'peak_bytes=' . $peak);
    }
}
