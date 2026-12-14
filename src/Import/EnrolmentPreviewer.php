<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\DatabaseException;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Stages one CSV in its own import session, classifies those rows in PostgreSQL,
 * and returns the preview a page at a time.
 *
 * Validation failures are stored so they stay in the preview, and they are
 * excluded from duplicate and role-conflict grouping. This class does not write
 * the enrolments table. eachWithoutPersisting() rolls the staging transaction
 * back so a dry run leaves every persistent table unchanged.
 */
final class EnrolmentPreviewer
{
    private const int BATCH_SIZE = 400;

    private const int PAGE_SIZE = 1000;

    private const string PENDING = 'pending';

    private EnrolmentCsvReader $reader;

    private DateTimeZone $utc;

    public function __construct(private readonly PDO $pdo, ?EnrolmentCsvReader $reader = null)
    {
        $this->reader = $reader ?? new EnrolmentCsvReader();
        $this->utc = new DateTimeZone('UTC');
    }

    public function prepare(string $csvPath): ImportSession
    {
        $this->pdo->beginTransaction();

        try {
            $sessionId = $this->stage($csvPath);
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->rollBack();
            throw $error;
        }

        return new ImportSession($sessionId);
    }

    /**
     * Classifies the file and yields preview rows, then rolls the transaction
     * back. Stopping early rolls back too. import_sessions, staged rows, and
     * enrolments are unchanged when the generator finishes.
     *
     * @return Generator<ClassifiedRow>
     */
    public function eachWithoutPersisting(string $csvPath): Generator
    {
        $this->pdo->beginTransaction();

        try {
            $sessionId = $this->stage($csvPath);
            yield from $this->each($sessionId);
        } finally {
            $this->rollBack();
        }
    }

    /**
     * @return list<ClassifiedRow>
     */
    public function page(
        string $sessionId,
        int $afterLine = 0,
        int $limit = 100,
        ?PreviewAction $action = null,
        ?PreviewReason $reason = null,
    ): array {
        $this->assertPage($afterLine, $limit);
        $this->requireSession($sessionId);

        $statement = $this->pdo->prepare(
            'SELECT line, action, reason
             FROM staged_enrolment_rows
             WHERE session_id = CAST(? AS uuid)
               AND line > ?
               AND (NOT CAST(? AS boolean) OR action = ?)
               AND (NOT CAST(? AS boolean) OR reason = ?)
             ORDER BY line
             LIMIT ?',
        );
        $statement->bindValue(1, $sessionId);
        $statement->bindValue(2, $afterLine, PDO::PARAM_INT);
        $statement->bindValue(3, $action instanceof PreviewAction ? 'true' : 'false');
        $statement->bindValue(4, $action?->value ?? '');
        $statement->bindValue(5, $reason instanceof PreviewReason ? 'true' : 'false');
        $statement->bindValue(6, $reason?->value ?? '');
        $statement->bindValue(7, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $this->classifiedRows($statement);
    }

    /**
     * @return Generator<ClassifiedRow>
     */
    public function each(string $sessionId): Generator
    {
        $afterLine = 0;
        do {
            $page = $this->page($sessionId, $afterLine, self::PAGE_SIZE);
            foreach ($page as $row) {
                $afterLine = $row->line;
                yield $row;
            }
        } while (count($page) === self::PAGE_SIZE);
    }

    /**
     * Skip and conflict rows, in line order, with the original CSV cells.
     *
     * @return Generator<RejectedPreviewRow>
     */
    public function eachRejected(string $sessionId): Generator
    {
        $afterLine = 0;
        do {
            $page = $this->rejectedPage($sessionId, $afterLine);
            foreach ($page as $row) {
                $afterLine = $row->line;
                yield $row;
            }
        } while (count($page) === self::PAGE_SIZE);
    }

    private function stage(string $csvPath): string
    {
        $sessionId = $this->insertSession();
        $batch = [];
        foreach ($this->reader->read($csvPath) as $row) {
            $batch[] = $row;
            if (count($batch) >= self::BATCH_SIZE) {
                $this->insertBatch($sessionId, $batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->insertBatch($sessionId, $batch);
        }

        $this->pdo->exec('SET LOCAL enable_nestloop = off');
        $this->markRoleConflicts($sessionId);
        $this->markLaterDuplicates($sessionId);
        $this->diffEligibleRows($sessionId);
        $this->markCreates($sessionId);
        $this->pdo->exec('SET LOCAL enable_nestloop = on');

        return $sessionId;
    }

    private function insertSession(): string
    {
        $id = $this->pdo->query(
            'INSERT INTO import_sessions (id) VALUES (gen_random_uuid()) RETURNING id',
        )->fetchColumn();

        if (!is_string($id) || $id === '') {
            throw new RuntimeException('PostgreSQL did not return an import session id.');
        }

        return $id;
    }

    /**
     * @param list<ValidatedRow|RejectedRow> $rows
     */
    private function insertBatch(string $sessionId, array $rows): void
    {
        $values = [];
        $parameters = [];
        foreach ($rows as $row) {
            $values[] = '(CAST(? AS uuid), ?, CAST(? AS boolean), ?, ?, ?, ?, ?, '
                . 'CAST(? AS timestamptz), CAST(? AS timestamptz), ?, CAST(? AS timestamptz), '
                . 'CAST(? AS jsonb), ?, ?)';
            $sourceValues = $this->sourceValues($row);
            if ($row instanceof ValidatedRow) {
                array_push(
                    $parameters,
                    $sessionId,
                    $row->line,
                    'true',
                    $row->email,
                    $row->firstName,
                    $row->lastName,
                    $row->courseCode,
                    $row->role,
                    $this->timestamp($row->startsAt),
                    $this->timestamp($row->endsAt),
                    $row->status,
                    $this->timestamp($row->sourceUpdatedAt),
                    $sourceValues,
                    self::PENDING,
                    self::PENDING,
                );
                continue;
            }

            array_push(
                $parameters,
                $sessionId,
                $row->line,
                'false',
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                $sourceValues,
                $row->action(),
                $row->reason->value,
            );
        }

        $sql = 'INSERT INTO staged_enrolment_rows (
            session_id, line, is_valid, email, first_name, last_name, course_code, role,
            starts_at, ends_at, status, source_updated_at, source_values, action, reason
        ) VALUES ' . implode(', ', $values);
        $this->pdo->prepare($sql)->execute($parameters);
    }

    private function markRoleConflicts(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'WITH mixed AS MATERIALIZED (
                 SELECT email, course_code
                 FROM staged_enrolment_rows
                 WHERE session_id = CAST(? AS uuid)
                   AND is_valid
                 GROUP BY email, course_code
                 HAVING COUNT(DISTINCT role) > 1
             )
             UPDATE staged_enrolment_rows AS staged
             SET action = ?, reason = ?
             FROM mixed
             WHERE staged.session_id = CAST(? AS uuid)
               AND staged.is_valid
               AND staged.email = mixed.email
               AND staged.course_code = mixed.course_code',
        );
        $statement->execute([
            $sessionId,
            PreviewAction::Conflict->value,
            PreviewReason::RoleConflictInFile->value,
            $sessionId,
        ]);
    }

    private function markLaterDuplicates(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'WITH first_row AS MATERIALIZED (
                 SELECT DISTINCT ON (email, course_code, role)
                     email,
                     course_code,
                     role,
                     line,
                     source_updated_at
                 FROM staged_enrolment_rows
                 WHERE session_id = CAST(? AS uuid)
                   AND is_valid
                   AND action = ?
                 ORDER BY email, course_code, role, line
             )
             UPDATE staged_enrolment_rows AS later
             SET action = ?,
                 reason = CASE
                     WHEN later.source_updated_at < first_row.source_updated_at THEN ?
                     ELSE ?
                 END
             FROM first_row
             WHERE later.session_id = CAST(? AS uuid)
               AND later.is_valid
               AND later.action = ?
               AND later.email = first_row.email
               AND later.course_code = first_row.course_code
               AND later.role = first_row.role
               AND later.line <> first_row.line',
        );
        $statement->execute([
            $sessionId,
            self::PENDING,
            PreviewAction::Skip->value,
            PreviewReason::StaleSource->value,
            PreviewReason::DuplicateInFile->value,
            $sessionId,
            self::PENDING,
        ]);
    }

    private function diffEligibleRows(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE staged_enrolment_rows AS staged
             SET action = CASE
                     WHEN stored.source_updated_at > staged.source_updated_at THEN ?
                     WHEN stored.first_name = staged.first_name
                      AND stored.last_name = staged.last_name
                      AND stored.role = staged.role
                      AND stored.starts_at = staged.starts_at
                      AND stored.ends_at = staged.ends_at
                      AND stored.status = staged.status
                      AND stored.source_updated_at = staged.source_updated_at THEN ?
                     ELSE ?
                 END,
                 reason = CASE
                     WHEN stored.source_updated_at > staged.source_updated_at THEN ?
                     ELSE ?
                 END
             FROM enrolments AS stored
             WHERE staged.session_id = CAST(? AS uuid)
               AND staged.is_valid
               AND staged.action = ?
               AND stored.email = staged.email
               AND stored.course_code = staged.course_code',
        );
        $statement->execute([
            PreviewAction::Skip->value,
            PreviewAction::Unchanged->value,
            PreviewAction::Update->value,
            PreviewReason::StaleSource->value,
            PreviewReason::Ok->value,
            $sessionId,
            self::PENDING,
        ]);
    }

    private function markCreates(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE staged_enrolment_rows
             SET action = ?, reason = ?
             WHERE session_id = CAST(? AS uuid)
               AND is_valid
               AND action = ?',
        );
        $statement->execute([
            PreviewAction::Create->value,
            PreviewReason::Ok->value,
            $sessionId,
            self::PENDING,
        ]);
    }

    private function timestamp(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone($this->utc)->format('Y-m-d H:i:s.uP');
    }

    /**
     * @return list<RejectedPreviewRow>
     */
    private function rejectedPage(string $sessionId, int $afterLine): array
    {
        $this->requireSession($sessionId);
        $statement = $this->pdo->prepare(
            'SELECT line, action, reason, source_values
             FROM staged_enrolment_rows
             WHERE session_id = CAST(? AS uuid)
               AND line > ?
               AND action IN (?, ?)
             ORDER BY line
             LIMIT ?',
        );
        $statement->bindValue(1, $sessionId);
        $statement->bindValue(2, $afterLine, PDO::PARAM_INT);
        $statement->bindValue(3, PreviewAction::Skip->value);
        $statement->bindValue(4, PreviewAction::Conflict->value);
        $statement->bindValue(5, self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->execute();

        $rows = [];
        while (($record = $statement->fetch()) !== false) {
            $rows[] = new RejectedPreviewRow(
                (int) $record['line'],
                PreviewAction::from((string) $record['action']),
                PreviewReason::from((string) $record['reason']),
                $this->sourceColumns($record['source_values']),
            );
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function sourceColumns(mixed $stored): array
    {
        if (!is_string($stored)) {
            throw new DatabaseException('Stored source values are unreadable.');
        }

        try {
            $decoded = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DatabaseException('Stored source values are unreadable.', 0, $error);
        }

        if (!is_array($decoded)) {
            throw new DatabaseException('Stored source values are unreadable.');
        }

        $columns = [];
        foreach (EnrolmentColumns::REQUIRED as $name) {
            $value = $decoded[$name] ?? '';
            if (!is_string($value)) {
                throw new DatabaseException('Stored source values are unreadable.');
            }

            $columns[$name] = $value;
        }

        return $columns;
    }

    private function sourceValues(ValidatedRow|RejectedRow $row): string
    {
        $source = $row instanceof ValidatedRow ? $row->sourceColumns : $row->columns;
        $ordered = [];
        foreach (EnrolmentColumns::REQUIRED as $name) {
            $value = $source[$name] ?? '';
            if (!is_string($value)) {
                throw new InvalidArgumentException('Source column values must be strings.');
            }

            $ordered[$name] = $value;
        }

        return json_encode(
            $ordered,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    private function assertPage(int $afterLine, int $limit): void
    {
        if ($afterLine < 0) {
            throw new InvalidArgumentException('afterLine must be zero or greater.');
        }

        if ($limit < 1 || $limit > self::PAGE_SIZE) {
            throw new InvalidArgumentException('limit must be between 1 and 1000.');
        }
    }

    private function requireSession(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM import_sessions WHERE id = CAST(? AS uuid)',
        );
        $statement->execute([$sessionId]);
        if ($statement->fetchColumn() === false) {
            throw new DatabaseException('Import session was not found.');
        }
    }

    /**
     * @return list<ClassifiedRow>
     */
    private function classifiedRows(PDOStatement $statement): array
    {
        $rows = [];
        while (($record = $statement->fetch()) !== false) {
            $rows[] = new ClassifiedRow(
                (int) $record['line'],
                PreviewAction::from((string) $record['action']),
                PreviewReason::from((string) $record['reason']),
            );
        }

        return $rows;
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
