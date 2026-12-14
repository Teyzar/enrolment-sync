<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PHPUnit\Framework\TestCase;

final class CliMemoryTest extends TestCase
{
    public function testDryRunOfTwoHundredThousandRowsStaysWithinTheMemoryLimit(): void
    {
        $pdo = PostgresFixture::pdo();
        PostgresFixture::reset($pdo);
        $before = [
            (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn(),
            (int) $pdo->query('SELECT COUNT(*) FROM import_sessions')->fetchColumn(),
            (int) $pdo->query('SELECT COUNT(*) FROM staged_enrolment_rows')->fetchColumn(),
        ];

        $path = CsvFixture::allocate();
        $output = CsvFixture::allocate() . '.json';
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

        $command = [
            PHP_BINARY,
            '-d',
            'memory_limit=128M',
            dirname(__DIR__) . '/tests/Support/run-cli-peak.php',
            'import',
            '--dry-run',
            '--format=json',
            '--file',
            $path,
        ];
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['file', $output, 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        self::assertIsResource($process);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        CsvFixture::remove($path);

        $error = is_string($stderr) ? $stderr : '';
        self::assertSame(0, $exitCode, $error);
        self::assertSame(
            1,
            preg_match('/peak_bytes=(\d+)/', $error, $matches),
            $error,
        );
        $peak = (int) $matches[1];
        file_put_contents(dirname(__DIR__) . '/var/cli-peak.txt', (string) $peak);
        self::assertLessThan(128 * 1024 * 1024, $peak, 'peak_bytes=' . $peak);

        $json = fopen($output, 'rb');
        self::assertNotFalse($json);
        $expectedStart = '{"rows":[{"line":1,"action":"create","reason":"ok"}';
        $prefix = fread($json, strlen($expectedStart));
        self::assertSame($expectedStart, $prefix);
        $count = substr_count(is_string($prefix) ? $prefix : '', '"line":');
        $carry = is_string($prefix) ? substr($prefix, -6) : '';
        while (!feof($json)) {
            $chunk = fread($json, 65536);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }

            $data = $carry . $chunk;
            $count += substr_count($data, '"line":') - substr_count($carry, '"line":');
            $carry = substr($data, -6);
        }
        fseek($json, -2, SEEK_END);
        $suffix = fread($json, 2);
        fclose($json);
        CsvFixture::remove($output);

        self::assertSame(200000, $count);
        self::assertSame(']}', $suffix);
        self::assertSame($before, [
            (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn(),
            (int) $pdo->query('SELECT COUNT(*) FROM import_sessions')->fetchColumn(),
            (int) $pdo->query('SELECT COUNT(*) FROM staged_enrolment_rows')->fetchColumn(),
        ]);
    }
}
