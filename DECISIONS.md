# Decisions

The brief leaves several rules implicit. These are the resolutions in the code.

## Rows the file does not mention are left in place

The brief says the file is the source of truth, and also that an older `source_updated_at` must not overwrite stored data. The preview actions are only `create`, `update`, `unchanged`, `skip`, and `conflict`. There is no delete action. An enrolment that is absent from the file stays in `enrolments`. A file row is written only when it is eligible and its `source_updated_at` is at least as new as the stored row.

## The natural key is normalised email plus course

Email is trimmed and stored in lower case. Course codes are trimmed and stored in upper case. Two rows that differ only by case are the same enrolment. Role is not part of the key. The same person can hold different courses. A different role on the same email and course, inside one file, is a conflict rather than an update.

## Validation stops at the first failure, in a fixed order

A non-empty address that does not match the email pattern is `invalid_email`, even when other cells are also wrong. An empty required cell, or a role or status outside `student`/`teacher`/`assistant` and `active`/`suspended`, is `missing_field`. An unparseable timestamp, including one that carries an offset, is `bad_date`. An end before the start is `ends_before_start`. A start equal to the end is valid. A row that fails validation is `skip` and is excluded from duplicate and role grouping.

## Names are normalised only for storage

Display names are trimmed, collapsed to single spaces, and stored as Unicode NFC. The values written to `rejects.csv` are the original CSV cells, not the normalised ones.

## Auckland wall times are stored in UTC

`starts_at`, `ends_at`, and `source_updated_at` are local datetimes with no offset. They are interpreted in `Pacific/Auckland`. A wall time that does not exist when the clocks move forward is `bad_date`. A wall time that occurs twice when the clocks move back is stored as the earlier UTC instant. Fractional seconds of up to six digits are kept.

## In-file duplicates are judged against the first row only

For the same email, course, and role, the earliest line stays eligible. Each later line is `duplicate_in_file`, or `stale_source` when its `source_updated_at` is older than that first row. Later lines are not compared with each other.

## Every row in a role conflict is a conflict

If one file contains more than one role for the same email and course, every valid row in that group is `conflict` / `role_conflict_in_file`. None of them is written. A stored enrolment for that key is left as it is.

## The database diff runs after the in-file rules

Eligible rows are compared with `enrolments`. A missing row is `create`. A row whose stored `source_updated_at` is newer is `skip` / `stale_source` and is not written. A row with the same name, role, status, timestamps, and `source_updated_at` is `unchanged`. Any other newer-or-equal row is `update`.

## Apply checks the database again

A preview can sit while another import changes `enrolments`. Apply takes a transaction-scoped advisory lock, classifies the eligible rows again, and writes creates and updates in that same transaction. A database error rolls the apply back. The preview's original action and reason stay on the staged row. The outcome of apply is stored separately and is what the result page and the CLI print. Applying the same session again, or importing the same file again, does not change stored enrolments.

## A dry run does not keep a session

The CLI dry run classifies inside a transaction and rolls it back, including when the caller stops early. `enrolments`, `import_sessions`, and `staged_enrolment_rows` are unchanged. The HTTP preview is different: it commits the session so a later apply can refer to that id.

## Extra CSV columns are ignored

Headers are matched by name, ignoring case, order, and a leading byte-order mark. A column such as `notes` is not stored. Duplicate required headers are rejected before any row is staged. Data line numbers start at 1 and still count blank records, so a reported line matches the file.

## Rejects are the skip and conflict rows, with the original cells

The brief asks for a `rejects.csv` of rows that need fixing and does not define its columns. The file contains `email`, `first_name`, `last_name`, `course_code`, `role`, `starts_at`, `ends_at`, `status`, `source_updated_at`, `line`, `action`, and `reason`. Quotes and line breaks in the original cells are escaped by the CSV writer. The download is streamed in pages.

## The HTTP API does not read a server path

The upload is the multipart `file` field or a raw `text/csv` / `application/octet-stream` body. Calling apply requires a session id that preview already created. The UI uses those routes and keeps only the current page, plus the numeric cursors needed for **Previous page**.

## Authentication and the MCP server are out of scope

The brief does not ask the API or UI to authenticate callers. The MCP server is described as optional and is not implemented.
