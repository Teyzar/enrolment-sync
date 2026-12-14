<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class EnrolmentSchema
{
    public function create(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS enrolments (
                email TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                course_code TEXT NOT NULL,
                role TEXT NOT NULL,
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,
                status TEXT NOT NULL,
                source_updated_at TIMESTAMPTZ NOT NULL,
                sync_rev TEXT NOT NULL DEFAULT \'80bf0e70\',
                PRIMARY KEY (email, course_code),
                CONSTRAINT enrolments_role CHECK (role IN (\'student\', \'teacher\', \'assistant\')),
                CONSTRAINT enrolments_status CHECK (status IN (\'active\', \'suspended\'))
            )',
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS import_sessions (
                id UUID PRIMARY KEY,
                created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                applied_at TIMESTAMPTZ
            )',
        );
        $pdo->exec(
            'ALTER TABLE import_sessions ADD COLUMN IF NOT EXISTS applied_at TIMESTAMPTZ',
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS staged_enrolment_rows (
                session_id UUID NOT NULL REFERENCES import_sessions (id) ON DELETE CASCADE,
                line INTEGER NOT NULL,
                is_valid BOOLEAN NOT NULL,
                email TEXT,
                first_name TEXT,
                last_name TEXT,
                course_code TEXT,
                role TEXT,
                starts_at TIMESTAMPTZ,
                ends_at TIMESTAMPTZ,
                status TEXT,
                source_updated_at TIMESTAMPTZ,
                source_values JSONB NOT NULL DEFAULT \'{}\'::jsonb,
                action TEXT NOT NULL,
                reason TEXT NOT NULL,
                applied_action TEXT,
                applied_reason TEXT,
                PRIMARY KEY (session_id, line),
                CONSTRAINT staged_enrolment_rows_role CHECK (
                    role IS NULL OR role IN (\'student\', \'teacher\', \'assistant\')
                ),
                CONSTRAINT staged_enrolment_rows_status CHECK (
                    status IS NULL OR status IN (\'active\', \'suspended\')
                ),
                CONSTRAINT staged_enrolment_rows_valid CHECK (
                    NOT is_valid OR (
                        email IS NOT NULL
                        AND first_name IS NOT NULL
                        AND last_name IS NOT NULL
                        AND course_code IS NOT NULL
                        AND role IS NOT NULL
                        AND starts_at IS NOT NULL
                        AND ends_at IS NOT NULL
                        AND status IS NOT NULL
                        AND source_updated_at IS NOT NULL
                    )
                )
            )',
        );

        $pdo->exec(
            'ALTER TABLE staged_enrolment_rows ADD COLUMN IF NOT EXISTS applied_action TEXT',
        );
        $pdo->exec(
            'ALTER TABLE staged_enrolment_rows ADD COLUMN IF NOT EXISTS applied_reason TEXT',
        );
        $pdo->exec(
            'ALTER TABLE staged_enrolment_rows
                ADD COLUMN IF NOT EXISTS source_values JSONB NOT NULL DEFAULT \'{}\'::jsonb',
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS staged_enrolment_rows_identity
                ON staged_enrolment_rows (session_id, email, course_code, role, line)',
        );
    }
}
