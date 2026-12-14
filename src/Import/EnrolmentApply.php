<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\DatabaseException;
use Generator;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Writes one prepared import session into enrolments.
 *
 * Only in-file eligible rows (create, update, unchanged) are considered, and
 * each is compared again with the current enrolment before it is written.
 * A dry run must not call this. It reads EnrolmentPreviewer::eachWithoutPersisting()
 * and rolls that transaction back. Callers page the result instead of loading every row.
 */
final class EnrolmentApply
{
    private const int PAGE_SIZE = 1000;

    private const int LOCK_KEY_1 = 804270;

    private const int LOCK_KEY_2 = 1616;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function apply(string $sessionId): void
    {
        $this->pdo->beginTransaction();

        try {
            $this->pdo->query(
                'SELECT pg_advisory_xact_lock(' . self::LOCK_KEY_1 . ', ' . self::LOCK_KEY_2 . ')',
            )->fetch();
            $this->requireSession($sessionId);
            $this->clearAppliedDecision($sessionId);
            $this->recheckEligible($sessionId);
            $this->copyIneligible($sessionId);
            $this->insertCreates($sessionId);
            $this->updateChanged($sessionId);
            $this->markApplied($sessionId);
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->rollBack();
            if ($error instanceof DatabaseException) {
                throw $error;
            }

            throw new DatabaseException('Import apply failed and was rolled back.', 0, $error);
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
        if ($afterLine < 0) {
            throw new InvalidArgumentException('afterLine must be zero or greater.');
        }

        if ($limit < 1 || $limit > self::PAGE_SIZE) {
            throw new InvalidArgumentException('limit must be between 1 and 1000.');
        }

        $this->requireApplied($sessionId);

        try {
            $statement = $this->pdo->prepare(
                'SELECT line, applied_action AS action, applied_reason AS reason
                 FROM staged_enrolment_rows
                 WHERE session_id = CAST(? AS uuid)
                   AND line > ?
                   AND (NOT CAST(? AS boolean) OR applied_action = ?)
                   AND (NOT CAST(? AS boolean) OR applied_reason = ?)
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
        } catch (PDOException $error) {
            throw new DatabaseException('Unable to read the import apply result.', 0, $error);
        }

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

    private function requireApplied(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT applied_at FROM import_sessions WHERE id = CAST(? AS uuid)',
        );
        $statement->execute([$sessionId]);
        $appliedAt = $statement->fetchColumn();
        if ($appliedAt === false) {
            throw new DatabaseException('Import session was not found.');
        }

        if ($appliedAt === null) {
            throw new DatabaseException('Import session has not been applied.');
        }
    }

    private function clearAppliedDecision(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE staged_enrolment_rows
             SET applied_action = NULL, applied_reason = NULL
             WHERE session_id = CAST(? AS uuid)',
        );
        $statement->execute([$sessionId]);
    }

    private function recheckEligible(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE staged_enrolment_rows AS staged
             SET applied_action = decision.applied_action,
                 applied_reason = decision.applied_reason
             FROM (
                 SELECT candidate.line,
                        CASE
                            WHEN stored.email IS NULL THEN ?
                            WHEN stored.source_updated_at > candidate.source_updated_at THEN ?
                            WHEN stored.first_name = candidate.first_name
                             AND stored.last_name = candidate.last_name
                             AND stored.role = candidate.role
                             AND stored.starts_at = candidate.starts_at
                             AND stored.ends_at = candidate.ends_at
                             AND stored.status = candidate.status
                             AND stored.source_updated_at = candidate.source_updated_at THEN ?
                            ELSE ?
                        END AS applied_action,
                        CASE
                            WHEN stored.email IS NOT NULL
                             AND stored.source_updated_at > candidate.source_updated_at THEN ?
                            ELSE ?
                        END AS applied_reason
                 FROM staged_enrolment_rows AS candidate
                 LEFT JOIN enrolments AS stored
                   ON stored.email = candidate.email
                  AND stored.course_code = candidate.course_code
                 WHERE candidate.session_id = CAST(? AS uuid)
                   AND candidate.is_valid
                   AND candidate.action IN (?, ?, ?)
             ) AS decision
             WHERE staged.session_id = CAST(? AS uuid)
               AND staged.line = decision.line',
        );
        $statement->execute([
            PreviewAction::Create->value,
            PreviewAction::Skip->value,
            PreviewAction::Unchanged->value,
            PreviewAction::Update->value,
            PreviewReason::StaleSource->value,
            PreviewReason::Ok->value,
            $sessionId,
            PreviewAction::Create->value,
            PreviewAction::Update->value,
            PreviewAction::Unchanged->value,
            $sessionId,
        ]);
    }

    private function copyIneligible(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE staged_enrolment_rows
             SET applied_action = action, applied_reason = reason
             WHERE session_id = CAST(? AS uuid)
               AND applied_action IS NULL',
        );
        $statement->execute([$sessionId]);
    }

    private function insertCreates(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO enrolments (
                 email, first_name, last_name, course_code, role,
                 starts_at, ends_at, status, source_updated_at
             )
             SELECT DISTINCT ON (email, course_code)
                 email, first_name, last_name, course_code, role,
                 starts_at, ends_at, status, source_updated_at
             FROM staged_enrolment_rows
             WHERE session_id = CAST(? AS uuid)
               AND applied_action = ?
             ORDER BY email, course_code, line
             ON CONFLICT (email, course_code) DO UPDATE
             SET first_name = EXCLUDED.first_name,
                 last_name = EXCLUDED.last_name,
                 role = EXCLUDED.role,
                 starts_at = EXCLUDED.starts_at,
                 ends_at = EXCLUDED.ends_at,
                 status = EXCLUDED.status,
                 source_updated_at = EXCLUDED.source_updated_at
             WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at',
        );
        $statement->execute([$sessionId, PreviewAction::Create->value]);
    }

    private function updateChanged(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE enrolments AS stored
             SET first_name = staged.first_name,
                 last_name = staged.last_name,
                 role = staged.role,
                 starts_at = staged.starts_at,
                 ends_at = staged.ends_at,
                 status = staged.status,
                 source_updated_at = staged.source_updated_at
             FROM staged_enrolment_rows AS staged
             WHERE staged.session_id = CAST(? AS uuid)
               AND staged.applied_action = ?
               AND stored.email = staged.email
               AND stored.course_code = staged.course_code
               AND stored.source_updated_at <= staged.source_updated_at',
        );
        $statement->execute([$sessionId, PreviewAction::Update->value]);
    }

    private function markApplied(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE import_sessions
             SET applied_at = CURRENT_TIMESTAMP
             WHERE id = CAST(? AS uuid)',
        );
        $statement->execute([$sessionId]);
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
