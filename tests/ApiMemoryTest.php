<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Tests\Support\ApiHarness;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PHPUnit\Framework\TestCase;

final class ApiMemoryTest extends TestCase
{
    public function testTwoHundredThousandRowUploadStaysWithinTheMemoryLimit(): void
    {
        $pdo = PostgresFixture::pdo();
        PostgresFixture::reset($pdo);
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

        $api = ApiHarness::start([], true);
        try {
            $created = $api->request('POST', '/imports', ['Content-Type: text/csv'], $path, 'raw', 300);
            self::assertSame(201, $created['status'], $created['body'] . $api->stderr());
            $decoded = json_decode($created['body'], true);
            self::assertIsArray($decoded);
            $sessionId = $decoded['session_id'];
            self::assertIsString($sessionId);

            $first = json_decode(
                $api->request('GET', '/imports/' . $sessionId . '/rows?limit=1')['body'],
                true,
            );
            $last = json_decode(
                $api->request('GET', '/imports/' . $sessionId . '/rows?after=199999&limit=1')['body'],
                true,
            );
            self::assertIsArray($first);
            self::assertIsArray($last);
            self::assertSame(1, $first['rows'][0]['line']);
            self::assertSame('create', $first['rows'][0]['action']);
            self::assertSame(200000, $last['rows'][0]['line']);
            self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
            self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM import_sessions')->fetchColumn());
            self::assertSame(
                1,
                preg_match('/peak_bytes=(\d+)/', $api->stderr(), $matches),
                $api->stderr(),
            );
            $peak = (int) $matches[1];
            file_put_contents(dirname(__DIR__) . '/var/api-peak.txt', (string) $peak);
            self::assertLessThan(128 * 1024 * 1024, $peak, 'peak_bytes=' . $peak);
        } finally {
            $api->stop();
            CsvFixture::remove($path);
            PostgresFixture::reset($pdo);
        }
    }
}
