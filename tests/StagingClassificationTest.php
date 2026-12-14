<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Csv\InvalidCsvHeaderException;
use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Import\EnrolmentPreviewer;
use EnrolmentSync\Import\PreviewAction;
use EnrolmentSync\Import\PreviewReason;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class StagingClassificationTest extends TestCase
{
    private PDO $pdo;

    private EnrolmentPreviewer $previewer;

    protected function setUp(): void
    {
        $this->pdo = PostgresFixture::pdo();
        PostgresFixture::reset($this->pdo);
        $this->previewer = new EnrolmentPreviewer($this->pdo);
    }

    public function testSchemaStoresUtcEnrolmentsAndRejectsADuplicateKey(): void
    {
        $version = $this->pdo->query('SHOW server_version')->fetchColumn();
        self::assertMatchesRegularExpression('/^16\./', (string) $version);

        $this->insertEnrolment('rev@example.com', 'PHY210', 'student', '2026-02-11 08:00:00+13');
        $revision = $this->pdo->query(
            "SELECT sync_rev::text FROM enrolments WHERE email = 'rev@example.com'",
        )->fetchColumn();
        self::assertSame('80bf0e70', $revision);

        $starts = $this->pdo->query(
            "SELECT starts_at AT TIME ZONE 'UTC' FROM enrolments WHERE email = 'rev@example.com'",
        )->fetchColumn();
        self::assertSame('2026-03-10 20:00:00', $starts);

        $this->expectException(PDOException::class);
        $this->insertEnrolment('rev@example.com', 'PHY210', 'teacher', '2026-02-11 08:00:00+13');
    }

    public function testSampleFileOnAnEmptyDatabase(): void
    {
        $session = $this->previewer->prepare(dirname(__DIR__) . '/sample/enrolments_sample.csv');
        $counts = [];
        $byLine = [];
        foreach ($this->previewer->each($session->id) as $row) {
            $key = $row->action->value . '/' . $row->reason->value;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $byLine[$row->line] = $key;
        }

        self::assertCount(4, $counts);
        self::assertSame(32, $counts['create/ok'] ?? 0);
        self::assertSame(1, $counts['skip/invalid_email'] ?? 0);
        self::assertSame(1, $counts['skip/missing_field'] ?? 0);
        self::assertSame(2, $counts['conflict/role_conflict_in_file'] ?? 0);
        self::assertSame('skip/invalid_email', $byLine[5]);
        self::assertSame('skip/missing_field', $byLine[10]);
        self::assertSame('conflict/role_conflict_in_file', $byLine[15]);
        self::assertSame('conflict/role_conflict_in_file', $byLine[16]);
        self::assertSame('create/ok', $byLine[13]);
        self::assertSame('create/ok', $byLine[20]);
    }

    public function testLaterRowsAreDuplicatesOrStaleAgainstTheFirstRowOnly(): void
    {
        $classified = $this->classify([
            $this->row(['source_updated_at' => '2026-02-11T08:00:00', 'first_name' => 'First']),
            $this->row(['source_updated_at' => '2026-02-01T08:00:00', 'first_name' => 'Older']),
            $this->row(['source_updated_at' => '2026-02-20T08:00:00', 'first_name' => 'Newer']),
            $this->row(['source_updated_at' => '2026-02-11T08:00:00', 'first_name' => 'Same']),
        ]);

        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $classified[1]);
        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $classified[2]);
        self::assertSame([PreviewAction::Skip, PreviewReason::DuplicateInFile], $classified[3]);
        self::assertSame([PreviewAction::Skip, PreviewReason::DuplicateInFile], $classified[4]);
    }

    public function testEveryRowInAMixedRoleGroupIsAConflictIncludingRepeats(): void
    {
        $classified = $this->classify([
            $this->row(['role' => 'student', 'source_updated_at' => '2026-02-11T08:00:00']),
            $this->row(['role' => 'student', 'source_updated_at' => '2026-02-01T08:00:00']),
            $this->row([
                'email' => 'USER@EXAMPLE.COM',
                'role' => 'teacher',
                'first_name' => 'Wiremu',
                'last_name' => 'Garcia',
                'source_updated_at' => '2026-02-20T08:00:00',
            ]),
        ]);

        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $classified[1]);
        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $classified[2]);
        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $classified[3]);
    }

    public function testAValidationFailureDoesNotJoinDuplicateOrRoleChecks(): void
    {
        $classified = $this->classify([
            $this->row(['email' => 'john@example.com@example.com', 'role' => 'teacher']),
            $this->row(['last_name' => '', 'role' => 'assistant']),
            $this->row(['role' => 'student', 'first_name' => 'Kept']),
            $this->row(['ends_at' => '2026-03-01T09:00:00', 'role' => 'teacher']),
        ]);

        self::assertSame([PreviewAction::Skip, PreviewReason::InvalidEmail], $classified[1]);
        self::assertSame([PreviewAction::Skip, PreviewReason::MissingField], $classified[2]);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $classified[3]);
        self::assertSame([PreviewAction::Skip, PreviewReason::EndsBeforeStart], $classified[4]);
    }

    public function testDifferentCoursesForOnePersonAreSeparateEnrolments(): void
    {
        $classified = $this->classify([
            $this->row(['course_code' => 'PHY210', 'role' => 'student']),
            $this->row(['course_code' => 'cs101', 'role' => 'teacher']),
        ]);

        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $classified[1]);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $classified[2]);
    }

    public function testEligibleRowsDiffAgainstStoredEnrolmentsWithoutWriting(): void
    {
        $this->insertEnrolment('same@example.com', 'PHY210', 'student', '2026-02-11 08:00:00+13', 'Linh');
        $this->insertEnrolment('older@example.com', 'PHY210', 'teacher', '2026-01-01 00:00:00+00', 'Stored');
        $this->insertEnrolment('newer@example.com', 'PHY210', 'student', '2026-06-01 00:00:00+00', 'Stored');
        $this->insertEnrolment('tie@example.com', 'PHY210', 'assistant', '2026-02-11 08:00:00+13', 'Stored');
        $this->insertEnrolment('ghost@example.com', 'HIST310', 'teacher', '2026-02-11 08:00:00+13', 'Ghost');

        $classified = $this->classify([
            $this->row(['email' => 'same@example.com']),
            $this->row(['email' => 'older@example.com', 'role' => 'student', 'first_name' => 'File']),
            $this->row(['email' => 'newer@example.com', 'first_name' => 'File']),
            $this->row(['email' => 'tie@example.com', 'role' => 'student', 'first_name' => 'File']),
            $this->row(['email' => 'fresh@example.com']),
        ]);

        self::assertSame([PreviewAction::Unchanged, PreviewReason::Ok], $classified[1]);
        self::assertSame([PreviewAction::Update, PreviewReason::Ok], $classified[2]);
        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $classified[3]);
        self::assertSame([PreviewAction::Update, PreviewReason::Ok], $classified[4]);
        self::assertSame([PreviewAction::Create, PreviewReason::Ok], $classified[5]);

        self::assertSame('Stored', $this->storedName('older@example.com'));
        self::assertSame('Stored', $this->storedName('newer@example.com'));
        self::assertSame('teacher', $this->storedRole('older@example.com'));
        self::assertSame('Ghost', $this->storedName('ghost@example.com'));
        self::assertSame(5, $this->enrolmentCount());
    }

    public function testAnInFileDuplicateIsNotDiffedWhenTheFirstRowIsStale(): void
    {
        $this->insertEnrolment('user@example.com', 'PHY210', 'student', '2026-06-01 00:00:00+00', 'Stored');

        $classified = $this->classify([
            $this->row(['source_updated_at' => '2026-02-11T08:00:00', 'first_name' => 'Middle']),
            $this->row(['source_updated_at' => '2026-02-20T08:00:00', 'first_name' => 'Newer']),
        ]);

        self::assertSame([PreviewAction::Skip, PreviewReason::StaleSource], $classified[1]);
        self::assertSame([PreviewAction::Skip, PreviewReason::DuplicateInFile], $classified[2]);
        self::assertSame('Stored', $this->storedName('user@example.com'));
    }

    public function testARoleConflictLeavesTheStoredEnrolmentUntouched(): void
    {
        $this->insertEnrolment('user@example.com', 'PHY210', 'assistant', '2026-01-01 00:00:00+00', 'Stored');

        $classified = $this->classify([
            $this->row(['role' => 'student']),
            $this->row(['role' => 'teacher']),
        ]);

        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $classified[1]);
        self::assertSame([PreviewAction::Conflict, PreviewReason::RoleConflictInFile], $classified[2]);
        self::assertSame('assistant', $this->storedRole('user@example.com'));
    }

    public function testPagesStayInFileOrderAndSessionsDoNotMix(): void
    {
        $firstPath = $this->file([
            $this->row(['email' => 'one@example.com']),
            $this->row(['email' => 'two@example.com']),
            $this->row(['email' => 'three@example.com']),
        ]);
        $secondPath = $this->file([
            $this->row(['email' => 'bad-email', 'first_name' => 'Only']),
        ]);

        try {
            $this->assertPagesAndSessions($firstPath, $secondPath);
        } finally {
            CsvFixture::remove($firstPath);
            CsvFixture::remove($secondPath);
        }
    }

    private function assertPagesAndSessions(string $firstPath, string $secondPath): void
    {
        $first = $this->previewer->prepare($firstPath);
        $second = $this->previewer->prepare($secondPath);

        $page = $this->previewer->page($first->id, 0, 2);
        self::assertSame([1, 2], array_map(static fn ($row): int => $row->line, $page));
        $next = $this->previewer->page($first->id, 2, 2);
        self::assertSame([3], array_map(static fn ($row): int => $row->line, $next));

        $other = [];
        foreach ($this->previewer->each($second->id) as $row) {
            $other[] = [$row->line, $row->action, $row->reason];
        }
        self::assertSame([
            [1, PreviewAction::Skip, PreviewReason::InvalidEmail],
        ], $other);
    }

    public function testABadHeaderRollsBackTheSession(): void
    {
        $path = CsvFixture::write("email\nuser@example.com\n");

        try {
            $this->previewer->prepare($path);
            self::fail('A missing required header must fail before classification.');
        } catch (InvalidCsvHeaderException) {
            $sessions = $this->pdo->query('SELECT COUNT(*) FROM import_sessions')->fetchColumn();
            self::assertSame(0, (int) $sessions);
        } finally {
            CsvFixture::remove($path);
        }
    }

    /**
     * @param list<array<string, string>> $rows
     * @return array<int, array{0: PreviewAction, 1: PreviewReason}>
     */
    private function classify(array $rows): array
    {
        $path = $this->file($rows);

        try {
            $session = $this->previewer->prepare($path);
            $classified = [];
            foreach ($this->previewer->each($session->id) as $row) {
                $classified[$row->line] = [$row->action, $row->reason];
            }

            return $classified;
        } finally {
            CsvFixture::remove($path);
        }
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function file(array $rows): string
    {
        return CsvFixture::fromRows(EnrolmentColumns::REQUIRED, $rows);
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

    private function insertEnrolment(
        string $email,
        string $courseCode,
        string $role,
        string $sourceUpdatedAt,
        string $firstName = 'Linh',
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO enrolments (
                email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $email,
            $firstName,
            'Nakamura',
            $courseCode,
            $role,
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
        $name = $statement->fetchColumn();
        self::assertIsString($name);

        return $name;
    }

    private function storedRole(string $email): string
    {
        $statement = $this->pdo->prepare('SELECT role FROM enrolments WHERE email = ?');
        $statement->execute([$email]);
        $role = $statement->fetchColumn();
        self::assertIsString($role);

        return $role;
    }

    private function enrolmentCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
    }
}
