<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Tests\Support\ApiHarness;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PDO;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private static ?ApiHarness $api = null;

    private PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        PostgresFixture::pdo();
        self::$api = ApiHarness::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$api?->stop();
    }

    protected function setUp(): void
    {
        $this->pdo = PostgresFixture::pdo();
        $this->removeGuard();
        PostgresFixture::reset($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->removeGuard();
    }

    public function testMultipartPreviewPaginatesAndFilters(): void
    {
        $path = $this->csv([
            $this->row('one@example.com', 'student'),
            $this->row('not-an-email', 'student'),
            $this->row('two@example.com', 'student'),
        ]);

        try {
            $created = $this->request('POST', '/imports', [], $path, 'multipart');
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(201, $created['status'], $created['body']);
        $sessionId = $this->decode($created)['session_id'];
        self::assertIsString($sessionId);
        $first = $this->decode($this->request('GET', '/imports/' . $sessionId . '/rows?limit=1'));
        self::assertSame(1, $first['rows'][0]['line']);
        self::assertSame('create', $first['rows'][0]['action']);
        self::assertSame('ok', $first['rows'][0]['reason']);
        self::assertSame(1, $first['next_after']);

        $lines = [$first['rows'][0]['line']];
        $after = $first['next_after'];
        while (is_int($after)) {
            $page = $this->decode($this->request(
                'GET',
                '/imports/' . $sessionId . '/rows?limit=1&after=' . $after,
            ));
            if ($page['rows'] === []) {
                self::assertNull($page['next_after']);
                break;
            }

            $lines[] = $page['rows'][0]['line'];
            $after = $page['next_after'];
        }

        self::assertSame([1, 2, 3], $lines);
        $skipped = $this->decode($this->request(
            'GET',
            '/imports/' . $sessionId . '/rows?action=skip&reason=invalid_email',
        ));
        self::assertSame([
            ['line' => 2, 'action' => 'skip', 'reason' => 'invalid_email'],
        ], $skipped['rows']);
        $creates = $this->decode($this->request('GET', '/imports/' . $sessionId . '/rows?action=create'));
        self::assertSame([1, 3], array_column($creates['rows'], 'line'));
        self::assertSame(0, $this->enrolmentCount());

        $badAction = $this->request('GET', '/imports/' . $sessionId . '/rows?action=nope');
        self::assertSame(400, $badAction['status']);
        self::assertSame(
            'Action must be create, update, unchanged, skip, or conflict.',
            $this->decode($badAction)['error'],
        );
        self::assertSame(400, $this->request('GET', '/imports/' . $sessionId . '/rows?limit=1001')['status']);
        self::assertSame(400, $this->request('GET', '/imports/' . $sessionId . '/rows?after=-1')['status']);
    }

    public function testRawUploadApplyRecheckAndRepeatedApply(): void
    {
        $path = $this->csv([$this->row('fresh@example.com', 'student', 'File')]);
        try {
            $created = $this->request(
                'POST',
                '/imports',
                ['Content-Type: text/csv'],
                $path,
                'raw',
            );
        } finally {
            CsvFixture::remove($path);
        }

        $sessionId = $this->decode($created)['session_id'];
        self::assertIsString($sessionId);
        $before = $this->request('GET', '/imports/' . $sessionId . '/result');
        self::assertSame(409, $before['status']);
        self::assertSame('Import session has not been applied.', $this->decode($before)['error']);

        $this->insertEnrolment('fresh@example.com', 'Stored', '2026-06-01 00:00:00+00');
        $applied = $this->request('POST', '/imports/' . $sessionId . '/apply');
        self::assertSame(200, $applied['status'], $applied['body']);
        self::assertSame(['session_id' => $sessionId], $this->decode($applied));
        self::assertSame('Stored', $this->storedName('fresh@example.com'));
        $result = $this->decode($this->request('GET', '/imports/' . $sessionId . '/result?action=skip'));
        self::assertSame([
            ['line' => 1, 'action' => 'skip', 'reason' => 'stale_source'],
        ], $result['rows']);
        self::assertNull($result['next_after']);

        $again = $this->request('POST', '/imports/' . $sessionId . '/apply');
        self::assertSame(200, $again['status'], $again['body']);
        self::assertSame(1, $this->enrolmentCount());
        self::assertSame('Stored', $this->storedName('fresh@example.com'));
    }

    public function testRejectsCsvContainsSkipAndConflictRowsOnly(): void
    {
        $path = $this->csv([
            $this->row('not-an-email', 'student'),
            $this->row('keep@example.com', 'student'),
            $this->row('other@example.com', 'student'),
            $this->row('other@example.com', 'teacher'),
        ]);
        try {
            $created = $this->request('POST', '/imports', ['Content-Type: text/csv'], $path, 'raw');
        } finally {
            CsvFixture::remove($path);
        }

        $sessionId = $this->decode($created)['session_id'];
        $response = $this->request('GET', '/imports/' . $sessionId . '/rejects.csv');
        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('text/csv', $response['headers']);
        self::assertStringContainsString('filename="rejects.csv"', $response['headers']);
        $cells = 'Linh,Nakamura,PHY210,%s,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00';
        self::assertSame(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,line,action,reason\n"
            . 'not-an-email,' . sprintf($cells, 'student') . ",1,skip,invalid_email\n"
            . 'other@example.com,' . sprintf($cells, 'student') . ",3,conflict,role_conflict_in_file\n"
            . 'other@example.com,' . sprintf($cells, 'teacher') . ",4,conflict,role_conflict_in_file\n",
            $response['body'],
        );
    }

    public function testRejectsCsvKeepsOriginalValuesAndEscapesThem(): void
    {
        $invalid = [
            'email' => ' not-an-email ',
            'first_name' => "Ann\nLinh",
            'last_name' => 'Smith, "Jr"',
            'course_code' => ' phy210 ',
            'role' => 'Student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ];
        $teacher = [
            'email' => ' User@Example.com ',
            'first_name' => '  Linh   Ann ',
            'last_name' => "O'Brien",
            'course_code' => 'phy210',
            'role' => 'Teacher',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ];
        $assistant = $this->row('user@example.com', 'assistant');
        $assistant['course_code'] = 'PHY210';
        $path = $this->csv([$invalid, $this->row('keep@example.com', 'student'), $teacher, $assistant]);
        try {
            $created = $this->request('POST', '/imports', ['Content-Type: text/csv'], $path, 'raw');
        } finally {
            CsvFixture::remove($path);
        }

        $sessionId = $this->decode($created)['session_id'];
        $response = $this->request('GET', '/imports/' . $sessionId . '/rejects.csv');
        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString("\"Smith, \"\"Jr\"\"\"", $response['body']);
        self::assertStringContainsString("\"Ann\nLinh\"", $response['body']);
        self::assertStringNotContainsString('keep@example.com', $response['body']);

        $parsed = $this->parseCsv($response['body']);
        self::assertSame(
            [...EnrolmentColumns::REQUIRED, 'line', 'action', 'reason'],
            $parsed[0],
        );
        self::assertCount(4, $parsed);
        $this->assertRejectedCsvRow($parsed[1], $invalid, '1', 'skip', 'invalid_email');
        $this->assertRejectedCsvRow($parsed[2], $teacher, '3', 'conflict', 'role_conflict_in_file');
        $this->assertRejectedCsvRow($parsed[3], $assistant, '4', 'conflict', 'role_conflict_in_file');
    }

    public function testInvalidUploadsAndRequests(): void
    {
        $json = $this->request(
            'POST',
            '/imports',
            ['Content-Type: application/json'],
            $this->write('{"path":"/etc/passwd"}'),
            'raw',
        );
        self::assertSame(400, $json['status']);
        self::assertSame(
            'Upload a CSV file in the file field or as a text/csv request body.',
            $this->decode($json)['error'],
        );
        self::assertStringContainsString('application/json', $json['headers']);

        $malformedPath = $this->write("email,notes\nuser@example.com,hello\n");
        $malformed = $this->request('POST', '/imports', ['Content-Type: text/csv'], $malformedPath, 'raw');
        self::assertSame(400, $malformed['status']);
        self::assertStringContainsString('missing required columns', $this->decode($malformed)['error']);

        $empty = $this->request('POST', '/imports');
        self::assertSame(400, $empty['status']);
        self::assertSame(
            '{"error":"Upload a CSV file in the file field or as a text/csv request body."}',
            $empty['body'],
        );
        self::assertSame(404, $this->request('GET', '/missing')['status']);
        self::assertSame(405, $this->request('POST', '/imports/00000000-0000-0000-0000-000000000001/rows')['status']);
        self::assertSame(400, $this->request('GET', '/imports/not-a-uuid/rows')['status']);
        self::assertSame(0, $this->enrolmentCount());
        CsvFixture::remove($malformedPath);
    }

    public function testUnknownSession(): void
    {
        $id = '00000000-0000-0000-0000-000000000001';
        foreach ([
            ['GET', '/imports/' . $id . '/rows'],
            ['POST', '/imports/' . $id . '/apply'],
            ['GET', '/imports/' . $id . '/rejects.csv'],
            ['GET', '/imports/' . $id . '/result'],
        ] as [$method, $path]) {
            $response = $this->request($method, $path);
            self::assertSame(404, $response['status'], $method . ' ' . $path);
            self::assertSame(['error' => 'Import session was not found.'], $this->decode($response));
        }
    }

    public function testDatabaseConnectionFailure(): void
    {
        $api = ApiHarness::start(['DB_PASSWORD' => 'wrong-password']);
        try {
            $path = $this->csv([$this->row('user@example.com', 'student')]);
            try {
                $response = $api->request('POST', '/imports', ['Content-Type: text/csv'], $path, 'raw');
            } finally {
                CsvFixture::remove($path);
            }
        } finally {
            $api->stop();
        }

        self::assertSame(500, $response['status']);
        self::assertSame(['error' => 'Unable to connect to PostgreSQL.'], $this->decode($response));
    }

    public function testApplyDatabaseErrorRollsBack(): void
    {
        $this->pdo->exec(
            'CREATE FUNCTION enrolment_api_guard_test() RETURNS trigger
             LANGUAGE plpgsql AS $$
             BEGIN
                 RAISE EXCEPTION \'forced apply failure\';
             END;
             $$',
        );
        $this->pdo->exec(
            'CREATE TRIGGER enrolment_api_guard_test
             BEFORE INSERT ON enrolments
             FOR EACH ROW EXECUTE FUNCTION enrolment_api_guard_test()',
        );
        $path = $this->csv([$this->row('ok@example.com', 'student')]);
        try {
            $created = $this->request('POST', '/imports', ['Content-Type: text/csv'], $path, 'raw');
            $sessionId = $this->decode($created)['session_id'];
            $applied = $this->request('POST', '/imports/' . $sessionId . '/apply');
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(500, $applied['status'], $applied['body']);
        self::assertSame(['error' => 'Import apply failed and was rolled back.'], $this->decode($applied));
        self::assertSame(0, $this->enrolmentCount());
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: string, body: string}
     */
    private function request(
        string $method,
        string $path,
        array $headers = [],
        ?string $upload = null,
        string $mode = 'none',
    ): array {
        self::assertInstanceOf(ApiHarness::class, self::$api);

        return self::$api->request($method, $path, $headers, $upload, $mode);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(array $response): array
    {
        $decoded = json_decode($response['body'], true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return list<list<string>>
     */
    private function parseCsv(string $body): array
    {
        $handle = fopen('php://temp', 'r+b');
        self::assertNotFalse($handle);
        fwrite($handle, $body);
        rewind($handle);
        $rows = [];
        while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = array_map(
                static fn (mixed $value): string => is_string($value) ? $value : '',
                $record,
            );
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @param list<string> $record
     * @param array<string, string> $original
     */
    private function assertRejectedCsvRow(
        array $record,
        array $original,
        string $line,
        string $action,
        string $reason,
    ): void {
        $expected = [];
        foreach (EnrolmentColumns::REQUIRED as $name) {
            $expected[] = $original[$name];
        }

        $expected[] = $line;
        $expected[] = $action;
        $expected[] = $reason;
        self::assertSame($expected, $record);
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function csv(array $rows): string
    {
        return CsvFixture::fromRows(EnrolmentColumns::REQUIRED, $rows);
    }

    private function write(string $contents): string
    {
        return CsvFixture::write($contents);
    }

    /**
     * @return array<string, string>
     */
    private function row(string $email, string $role, string $firstName = 'Linh'): array
    {
        return [
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => $role,
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ];
    }

    private function insertEnrolment(string $email, string $firstName, string $sourceUpdatedAt): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO enrolments (
                email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $email,
            $firstName,
            'Nakamura',
            'PHY210',
            'student',
            '2026-03-11 09:00:00+13',
            '2026-11-11 17:00:00+13',
            'active',
            $sourceUpdatedAt,
        ]);
    }

    private function storedName(string $email): string
    {
        $statement = $this->pdo->prepare('SELECT first_name FROM enrolments WHERE email = ?');
        $statement->execute([$email]);
        $value = $statement->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function enrolmentCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
    }

    private function removeGuard(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS enrolment_api_guard_test ON enrolments');
        $this->pdo->exec('DROP FUNCTION IF EXISTS enrolment_api_guard_test()');
    }
}
