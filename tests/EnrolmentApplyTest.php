<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Database\DatabaseException;
use EnrolmentSync\Import\EnrolmentApply;
use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Import\EnrolmentPreviewer;
use EnrolmentSync\Import\PreviewAction;
use EnrolmentSync\Import\PreviewReason;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PDO;
use PHPUnit\Framework\TestCase;

final class EnrolmentApplyTest extends TestCase
{
    private PDO $pdo;

    private EnrolmentPreviewer $previewer;

    private EnrolmentApply $apply;

    protected function setUp(): void
    {
        $this->pdo = PostgresFixture::pdo();
        PostgresFixture::reset($this->pdo);
        $this->previewer = new EnrolmentPreviewer($this->pdo);
        $this->apply = new EnrolmentApply($this->pdo);
        $this->removeApplyGuard();
    }

    protected function tearDown(): void
    {
        $this->removeApplyGuard();
    }

    public function testCreatePersistsTheRowAndKeepsThePreview(): void
    {
        $session = $this->prepare([$this->row(['email' => 'fresh@example.com'])]);

        self::assertNull($this->appliedAt($session->id));
        self::assertSame(0, $this->enrolmentCount());
        $this->apply->apply($session->id);

        self::assertSame('Linh', $this->storedValue('fresh@example.com', 'first_name'));
        self::assertSame('PHY210', $this->storedValue('fresh@example.com', 'course_code'));
        self::assertSame('student', $this->storedValue('fresh@example.com', 'role'));
        self::assertSame('80bf0e70', $this->storedValue('fresh@example.com', 'sync_rev'));
        self::assertSame(
            [PreviewAction::Create, PreviewReason::Ok],
            $this->appliedRows($session->id)[1],
        );
        self::assertSame(
            [PreviewAction::Create, PreviewReason::Ok],
            $this->previewRows($session->id)[1],
        );
    }

    public function testUpdateReplacesOlderStoredData(): void
    {
        $this->insertEnrolment('older@example.com', 'teacher', '2026-01-01 00:00:00+00', 'Stored');
        $session = $this->prepare([
            $this->row(['email' => 'older@example.com', 'role' => 'student', 'first_name' => 'File']),
        ]);

        self::assertSame([PreviewAction::Update, PreviewReason::Ok], $this->previewRows($session->id)[1]);
        $this->apply->apply($session->id);

        self::assertSame('File', $this->storedValue('older@example.com', 'first_name'));
        self::assertSame('student', $this->storedValue('older@example.com', 'role'));
        self::assertSame('80bf0e70', $this->storedValue('older@example.com', 'sync_rev'));
        self::assertSame([PreviewAction::Update, PreviewReason::Ok], $this->appliedRows($session->id)[1]);
    }

    public function testUnchangedApplyDoesNotRewriteTheStoredRow(): void
    {
        $this->insertEnrolment('same@example.com', 'student', '2026-02-11 08:00:00+13', 'Linh');
        $session = $this->prepare([$this->row(['email' => 'same@example.com'])]);

        $this->apply->apply($session->id);

        self::assertSame('Linh', $this->storedValue('same@example.com', 'first_name'));
        self::assertSame('student', $this->storedValue('same@example.com', 'role'));
        self::assertSame(1, $this->enrolmentCount());
        self::assertSame([PreviewAction::Unchanged, PreviewReason::Ok], $this->appliedRows($session->id)[1]);
    }

    public function testANewerStoredRowIsNotOverwritten(): void
    {
        $this->insertEnrolment('newer@example.com', 'student', '2026-06-01 00:00:00+00', 'Stored');
        $session = $this->prepare([$this->row(['email' => 'newer@example.com', 'first_name' => 'File'])]);

        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $this->previewRows($session->id)[1]);
        $this->apply->apply($session->id);

        self::assertSame('Stored', $this->storedValue('newer@example.com', 'first_name'));
        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $this->appliedRows($session->id)[1]);
    }

    public function testApplyRechecksAPreviewThatHasBecomeStale(): void
    {
        $session = $this->prepare([$this->row(['email' => 'raced@example.com', 'first_name' => 'File'])]);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $this->previewRows($session->id)[1]);
        $this->insertEnrolment('raced@example.com', 'student', '2026-06-01 00:00:00+00', 'Stored');

        $this->apply->apply($session->id);

        self::assertSame('Stored', $this->storedValue('raced@example.com', 'first_name'));
        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $this->appliedRows($session->id)[1]);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $this->previewRows($session->id)[1]);
    }

    public function testRepeatedApplyAndRepeatedImportDoNotChangeStoredData(): void
    {
        $first = $this->prepare([$this->row(['email' => 'repeat@example.com', 'first_name' => 'Linh'])]);
        $this->apply->apply($first->id);
        $this->apply->apply($first->id);

        self::assertSame(1, $this->enrolmentCount());
        self::assertSame('Linh', $this->storedValue('repeat@example.com', 'first_name'));
        self::assertSame([PreviewAction::Unchanged, PreviewReason::Ok], $this->appliedRows($first->id)[1]);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $this->previewRows($first->id)[1]);

        $second = $this->prepare([$this->row(['email' => 'repeat@example.com', 'first_name' => 'Linh'])]);
        self::assertSame([PreviewAction::Unchanged, PreviewReason::Ok], $this->previewRows($second->id)[1]);
        $this->apply->apply($second->id);

        self::assertSame(1, $this->enrolmentCount());
        self::assertSame('Linh', $this->storedValue('repeat@example.com', 'first_name'));
        self::assertSame([PreviewAction::Unchanged, PreviewReason::Ok], $this->appliedRows($second->id)[1]);
    }

    public function testValidationDuplicatesConflictsAndStaleRowsAreNotWritten(): void
    {
        $this->insertEnrolment('kept@example.com', 'student', '2026-06-01 00:00:00+00', 'Stored');
        $session = $this->prepare([
            $this->row(['email' => 'user@example.com', 'first_name' => 'First']),
            $this->row([
                'email' => 'user@example.com',
                'first_name' => 'Later',
                'source_updated_at' => '2026-02-20T08:00:00',
            ]),
            $this->row(['email' => 'john@example.com@example.com']),
            $this->row(['email' => 'other@example.com', 'role' => 'student']),
            $this->row(['email' => 'other@example.com', 'role' => 'teacher']),
            $this->row(['email' => 'kept@example.com', 'first_name' => 'File']),
        ]);

        $this->apply->apply($session->id);

        self::assertSame('First', $this->storedValue('user@example.com', 'first_name'));
        self::assertSame('Stored', $this->storedValue('kept@example.com', 'first_name'));
        self::assertFalse($this->enrolmentExists('other@example.com'));
        self::assertSame(2, $this->enrolmentCount());
        $results = $this->appliedRows($session->id);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $results[1]);
        self::assertSame([PreviewAction::Skip, PreviewReason::DuplicateInFile], $results[2]);
        self::assertSame([PreviewAction::Skip, PreviewReason::InvalidEmail], $results[3]);
        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $results[4]);
        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $results[5]);
        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $results[6]);
    }

    public function testADatabaseErrorRollsBackTheWholeApply(): void
    {
        $this->pdo->exec(
            'CREATE FUNCTION enrolment_apply_guard_test() RETURNS trigger
             LANGUAGE plpgsql AS $$
             BEGIN
                 IF NEW.email = \'boom@example.com\' THEN
                     RAISE EXCEPTION \'forced apply failure\';
                 END IF;
                 RETURN NEW;
             END;
             $$',
        );
        $this->pdo->exec(
            'CREATE TRIGGER enrolment_apply_guard_test
             BEFORE INSERT ON enrolments
             FOR EACH ROW EXECUTE FUNCTION enrolment_apply_guard_test()',
        );
        $session = $this->prepare([
            $this->row(['email' => 'ok@example.com']),
            $this->row(['email' => 'boom@example.com']),
        ]);

        try {
            $this->apply->apply($session->id);
            self::fail('A database error must roll the apply back.');
        } catch (DatabaseException $error) {
            self::assertSame('Import apply failed and was rolled back.', $error->getMessage());
            self::assertNotNull($error->getPrevious());
            self::assertSame(0, $this->enrolmentCount());
            self::assertNull($this->appliedAt($session->id));
        }
    }

    public function testConcurrentAppliesCannotCorruptTheSharedEnrolment(): void
    {
        $older = $this->prepare([
            $this->row([
                'email' => 'shared@example.com',
                'first_name' => 'Older',
                'source_updated_at' => '2026-02-01T08:00:00',
            ]),
            $this->row(['email' => 'only-older@example.com', 'first_name' => 'OlderOnly']),
        ]);
        $newer = $this->prepare([
            $this->row([
                'email' => 'shared@example.com',
                'first_name' => 'Newer',
                'source_updated_at' => '2026-03-20T08:00:00',
            ]),
            $this->row(['email' => 'only-newer@example.com', 'first_name' => 'NewerOnly']),
        ]);

        $this->runAppliesInParallel($older->id, $newer->id);

        self::assertSame(3, $this->enrolmentCount());
        self::assertSame('Newer', $this->storedValue('shared@example.com', 'first_name'));
        self::assertSame('OlderOnly', $this->storedValue('only-older@example.com', 'first_name'));
        self::assertSame('NewerOnly', $this->storedValue('only-newer@example.com', 'first_name'));
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function prepare(array $rows): \EnrolmentSync\Import\ImportSession
    {
        $path = CsvFixture::fromRows(EnrolmentColumns::REQUIRED, $rows);

        try {
            return $this->previewer->prepare($path);
        } finally {
            CsvFixture::remove($path);
        }
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'email' => 'user@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides);
    }

    private function insertEnrolment(string $email, string $role, string $sourceUpdatedAt, string $firstName): void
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
            $role,
            '2026-03-11 09:00:00+13',
            '2026-11-11 17:00:00+13',
            'active',
            $sourceUpdatedAt,
        ]);
    }

    private function storedValue(string $email, string $column): string
    {
        $statement = $this->pdo->prepare(sprintf('SELECT %s FROM enrolments WHERE email = ?', $column));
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

    private function appliedAt(string $sessionId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT applied_at FROM import_sessions WHERE id = CAST(? AS uuid)',
        );
        $statement->execute([$sessionId]);
        $value = $statement->fetchColumn();
        if ($value === false || $value === null) {
            return null;
        }

        return (string) $value;
    }

    /**
     * @return array<int, array{0: PreviewAction, 1: PreviewReason}>
     */
    private function appliedRows(string $sessionId): array
    {
        $rows = [];
        foreach ($this->apply->each($sessionId) as $row) {
            $rows[$row->line] = [$row->action, $row->reason];
        }

        return $rows;
    }

    /**
     * @return array<int, array{0: PreviewAction, 1: PreviewReason}>
     */
    private function previewRows(string $sessionId): array
    {
        $rows = [];
        foreach ($this->previewer->each($sessionId) as $row) {
            $rows[$row->line] = [$row->action, $row->reason];
        }

        return $rows;
    }

    private function runAppliesInParallel(string $olderSessionId, string $newerSessionId): void
    {
        $command = escapeshellarg(PHP_BINARY)
            . ' '
            . escapeshellarg(dirname(__DIR__) . '/tests/Support/run-apply.php');
        $older = $this->startProcess($command . ' ' . escapeshellarg($olderSessionId));
        $newer = $this->startProcess($command . ' ' . escapeshellarg($newerSessionId));
        $olderResult = $this->finishProcess($older);
        $newerResult = $this->finishProcess($newer);

        self::assertSame(0, $olderResult['exit'], $olderResult['output']);
        self::assertSame(0, $newerResult['exit'], $newerResult['output']);
    }

    /**
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private function startProcess(string $command): array
    {
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $started
     * @return array{exit: int, output: string}
     */
    private function finishProcess(array $started): array
    {
        $stdout = stream_get_contents($started['stdout']);
        $stderr = stream_get_contents($started['stderr']);
        fclose($started['stdout']);
        fclose($started['stderr']);

        return [
            'exit' => proc_close($started['process']),
            'output' => (string) $stdout . (string) $stderr,
        ];
    }

    private function removeApplyGuard(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS enrolment_apply_guard_test ON enrolments');
        $this->pdo->exec('DROP FUNCTION IF EXISTS enrolment_apply_guard_test()');
    }
}
