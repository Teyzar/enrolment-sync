<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Database\EnrolmentSchema;
use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PDO;
use PHPUnit\Framework\TestCase;

final class CliSyncTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = PostgresFixture::pdo();
        (new EnrolmentSchema())->create($this->pdo);
        $this->removeGuard();
        PostgresFixture::reset($this->pdo);
    }

    protected function tearDown(): void
    {
        (new EnrolmentSchema())->create($this->pdo);
        $this->removeGuard();
    }

    public function testJsonDryRunMatchesTheContractAndChangesNothing(): void
    {
        $this->seedKeptEnrolment('Stored', '2026-02-11 08:00:00+13');
        $this->seedSession();
        $before = $this->fingerprint();
        $path = $this->csv([
            $this->row('fresh@example.com', 'Linh', '2026-02-11T08:00:00'),
            $this->row('kept@example.com', 'File', '2026-06-01T00:00:00'),
        ]);

        try {
            $result = $this->runSync([
                'import',
                '--file',
                $path,
                '--dry-run',
                '--format=json',
            ]);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,"action":"update","reason":"ok"}]}',
            $result['stdout'],
        );
        self::assertSame($before, $this->fingerprint());
        self::assertSame('Stored', $this->storedName('kept@example.com'));
        self::assertFalse($this->enrolmentExists('fresh@example.com'));
    }

    public function testTextIsTheDefaultAndApplyPersistsTheImport(): void
    {
        $path = $this->csv([$this->row('user@example.com', 'Linh', '2026-02-11T08:00:00')]);

        try {
            $created = $this->runSync(['import', '--file=' . $path, '--format=json']);
            $repeated = $this->runSync(['import', '--file', $path]);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(0, $created['exit'], $created['stderr']);
        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"}]}',
            $created['stdout'],
        );
        self::assertSame('Linh', $this->storedName('user@example.com'));
        self::assertSame(0, $repeated['exit'], $repeated['stderr']);
        self::assertSame("1 unchanged ok\n", $repeated['stdout']);
        self::assertSame(1, $this->enrolmentCount());
    }

    public function testApplySkipsANewerStoredRow(): void
    {
        $this->seedKeptEnrolment('Stored', '2026-06-01 00:00:00+00');
        $path = $this->csv([$this->row('kept@example.com', 'File', '2026-02-11T08:00:00')]);

        try {
            $result = $this->runSync(['import', '--format', 'json', '--file', $path]);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(
            '{"rows":[{"line":1,"action":"skip","reason":"stale_source"}]}',
            $result['stdout'],
        );
        self::assertSame('Stored', $this->storedName('kept@example.com'));
    }

    public function testCreateSchemaIsSafeToRunTwice(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS staged_enrolment_rows, import_sessions, enrolments');

        $first = $this->runSync(['create-schema']);
        $second = $this->runSync(['create-schema']);
        $this->seedKeptEnrolment('Stored', '2026-02-11 08:00:00+13');
        $third = $this->runSync(['create-schema']);

        self::assertSame(0, $first['exit'], $first['stderr']);
        self::assertSame(0, $second['exit'], $second['stderr']);
        self::assertSame(0, $third['exit'], $third['stderr']);
        self::assertSame('', $first['stdout']);
        self::assertSame('', $second['stdout']);
        self::assertSame('', $third['stdout']);
        self::assertSame('Stored', $this->storedName('kept@example.com'));
        self::assertTrue($this->tableExists('enrolments'));
        self::assertTrue($this->tableExists('import_sessions'));
        self::assertTrue($this->tableExists('staged_enrolment_rows'));
    }

    /**
     * @param list<string> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInvocations')]
    public function testInvalidArgumentsExitNonZero(array $arguments): void
    {
        $result = $this->runSync($arguments);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Usage: php bin/sync', $result['stderr']);
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function invalidInvocations(): array
    {
        return [
            'no command' => [[]],
            'unknown command' => [['inspect']],
            'import without file' => [['import']],
            'missing file value' => [['import', '--file']],
            'bad format' => [['import', '--file', 'rows.csv', '--format=xml']],
            'unknown option' => [['import', '--file', 'rows.csv', '--verbose']],
            'schema arguments' => [['create-schema', '--dry-run']],
            'duplicate file' => [['import', '--file', 'a.csv', '--file', 'b.csv']],
        ];
    }

    public function testMissingFileExitsNonZero(): void
    {
        $path = dirname(__DIR__) . '/var/missing-enrolments.csv';
        CsvFixture::remove($path);
        $result = $this->runSync(['import', '--dry-run', '--format=json', '--file', $path]);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Unable to read CSV file', $result['stderr']);
        self::assertSame(0, $this->enrolmentCount());
    }

    public function testUnreadableFileExitsNonZero(): void
    {
        $path = CsvFixture::write("email\n");
        chmod($path, 0000);

        try {
            $result = $this->runSync(['import', '--file', $path, '--format=text']);
        } finally {
            chmod($path, 0644);
            CsvFixture::remove($path);
        }

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Unable to read CSV file', $result['stderr']);
    }

    public function testMalformedCsvExitsNonZeroWithoutWriting(): void
    {
        $path = CsvFixture::write("email,notes\nuser@example.com,hello\n");

        try {
            $result = $this->runSync(['import', '--format=json', '--file', $path]);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('missing required columns', $result['stderr']);
        self::assertSame(0, $this->enrolmentCount());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM import_sessions')->fetchColumn());
    }

    public function testDatabaseConnectionFailureExitsNonZero(): void
    {
        $path = $this->csv([$this->row('user@example.com', 'Linh', '2026-02-11T08:00:00')]);

        try {
            $import = $this->runSync(
                ['import', '--dry-run', '--format=json', '--file', $path],
                ['DB_PASSWORD' => 'wrong-password'],
            );
            $schema = $this->runSync(['create-schema'], ['DB_PASSWORD' => 'wrong-password']);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(1, $import['exit']);
        self::assertSame('', $import['stdout']);
        self::assertStringContainsString('Unable to connect to PostgreSQL.', $import['stderr']);
        self::assertSame(1, $schema['exit']);
        self::assertSame('', $schema['stdout']);
        self::assertStringContainsString('Unable to connect to PostgreSQL.', $schema['stderr']);
    }

    public function testApplyDatabaseErrorRollsBackAndPrintsNothing(): void
    {
        $this->pdo->exec(
            'CREATE FUNCTION enrolment_cli_guard_test() RETURNS trigger
             LANGUAGE plpgsql AS $$
             BEGIN
                 RAISE EXCEPTION \'forced apply failure\';
             END;
             $$',
        );
        $this->pdo->exec(
            'CREATE TRIGGER enrolment_cli_guard_test
             BEFORE INSERT ON enrolments
             FOR EACH ROW EXECUTE FUNCTION enrolment_cli_guard_test()',
        );
        $path = $this->csv([
            $this->row('ok@example.com', 'Linh', '2026-02-11T08:00:00'),
            $this->row('boom@example.com', 'Linh', '2026-02-11T08:00:00'),
        ]);

        try {
            $result = $this->runSync(['import', '--format=json', '--file', $path]);
        } finally {
            CsvFixture::remove($path);
        }

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Import apply failed and was rolled back.', $result['stderr']);
        self::assertSame(0, $this->enrolmentCount());
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function csv(array $rows): string
    {
        return CsvFixture::fromRows(EnrolmentColumns::REQUIRED, $rows);
    }

    /**
     * @return array<string, string>
     */
    private function row(string $email, string $firstName, string $sourceUpdatedAt): array
    {
        return [
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => $sourceUpdatedAt,
        ];
    }

    private function seedKeptEnrolment(string $firstName, string $sourceUpdatedAt): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO enrolments (
                email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            'kept@example.com',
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

    private function seedSession(): void
    {
        $this->pdo->exec(
            "INSERT INTO import_sessions (id) VALUES ('11111111-1111-1111-1111-111111111111')",
        );
        $statement = $this->pdo->prepare(
            'INSERT INTO staged_enrolment_rows (session_id, line, is_valid, action, reason)
             VALUES (CAST(? AS uuid), 1, false, ?, ?)',
        );
        $statement->execute([
            '11111111-1111-1111-1111-111111111111',
            'skip',
            'invalid_email',
        ]);
    }

    private function fingerprint(): string
    {
        $enrolments = $this->pdo->query(
            'SELECT email, first_name, last_name, course_code, role, status,
                    starts_at AT TIME ZONE \'UTC\',
                    ends_at AT TIME ZONE \'UTC\',
                    source_updated_at AT TIME ZONE \'UTC\'
             FROM enrolments
             ORDER BY email, course_code',
        )->fetchAll();
        $sessions = $this->pdo->query(
            'SELECT id::text AS id, applied_at FROM import_sessions ORDER BY id',
        )->fetchAll();
        $staged = $this->pdo->query(
            'SELECT session_id::text AS session_id, line, is_valid, action, reason
             FROM staged_enrolment_rows
             ORDER BY session_id, line',
        )->fetchAll();

        $encoded = json_encode([$enrolments, $sessions, $staged], JSON_THROW_ON_ERROR);
        self::assertIsString($encoded);

        return $encoded;
    }

    private function storedName(string $email): string
    {
        $statement = $this->pdo->prepare('SELECT first_name FROM enrolments WHERE email = ?');
        $statement->execute([$email]);
        $value = $statement->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function enrolmentExists(string $email): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM enrolments WHERE email = ?');
        $statement->execute([$email]);

        return $statement->fetchColumn() !== false;
    }

    private function enrolmentCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
    }

    private function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = \'public\' AND table_name = ?',
        );
        $statement->execute([$table]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runSync(array $arguments, array $environment = []): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/sync'], $arguments);
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $this->environment($environment),
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function environment(array $overrides): array
    {
        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }

        foreach ($_ENV as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $environment[$key] = $value;
            }
        }

        foreach ($overrides as $key => $value) {
            $environment[$key] = $value;
        }

        return $environment;
    }

    private function removeGuard(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS enrolment_cli_guard_test ON enrolments');
        $this->pdo->exec('DROP FUNCTION IF EXISTS enrolment_cli_guard_test()');
    }
}
