<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Import\EnrolmentPreviewer;
use EnrolmentSync\Import\PreviewAction;
use EnrolmentSync\Import\PreviewReason;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\PostgresFixture;
use PDO;
use PHPUnit\Framework\TestCase;

final class DryRunPreviewTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = PostgresFixture::pdo();
        PostgresFixture::reset($this->pdo);
    }

    public function testUncommittedPreviewIsInvisibleAndEarlyStopRollsBack(): void
    {
        $other = (new ConnectionFactory())->open(DatabaseConfig::fromServer());
        $before = $this->counts($other);
        $path = CsvFixture::fromRows(EnrolmentColumns::REQUIRED, [
            $this->row('fresh@example.com'),
            $this->row('other@example.com'),
        ]);

        try {
            $previewer = new EnrolmentPreviewer($this->pdo);
            foreach ($previewer->eachWithoutPersisting($path) as $row) {
                self::assertSame([PreviewAction::Create, PreviewReason::Ok], [$row->action, $row->reason]);
                self::assertSame($before, $this->counts($other));
                break;
            }
        } finally {
            CsvFixture::remove($path);
        }

        self::assertFalse($this->pdo->inTransaction());
        self::assertSame($before, $this->counts($this->pdo));
        self::assertSame($before, $this->counts($other));
    }

    /**
     * @return array{sessions: int, staged: int, enrolments: int}
     */
    private function counts(PDO $pdo): array
    {
        return [
            'sessions' => (int) $pdo->query('SELECT COUNT(*) FROM import_sessions')->fetchColumn(),
            'staged' => (int) $pdo->query('SELECT COUNT(*) FROM staged_enrolment_rows')->fetchColumn(),
            'enrolments' => (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function row(string $email): array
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
