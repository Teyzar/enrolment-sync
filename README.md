# Enrolment Sync

Enrolment Sync loads a student-information CSV into PostgreSQL. The same import core serves a web UI, a PHP CLI, and a small HTTP API. A file is parsed and validated, classified into a preview, and applied only when you ask it to be.

## Requirements

- Docker, for the full stack
- PHP 8.4 with `intl`, `mbstring`, and `pdo_pgsql`, for the CLI and tests on the host
- Composer, for PHP dependencies
- Node.js 22, for the UI tests on the host

## Configuration

The API and CLI read the database from the environment. An empty password is kept when `DB_PASSWORD` is set to an empty string. When a variable is absent, the default is:

| Variable | Default |
|---|---|
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | `5432` |
| `DB_NAME` | `sync` |
| `DB_USER` | `sync` |
| `DB_PASSWORD` | `sync` |

Compose uses the same names for the Postgres role and database. `DB_PUBLISH_PORT` is the host port for Postgres (default `5432`). `API_PUBLISH_PORT` is the host port for the API (default `8080`). `WEB_PUBLISH_PORT` is the host port for the UI (default `5173`).

Inside Compose, the API uses `DB_HOST=db` and `DB_PORT=5432`. Commands run on the host, including the CLI and PHPUnit, use `DB_PORT`. That value must be the same number as `DB_PUBLISH_PORT`.

## Setup

From the repository root, install the PHP dependencies first. `vendor/` is not in the repository, and the API container reads it from the host:

```bash
composer install
docker compose up
```

That starts PostgreSQL 16, the PHP 8.4 API, and the Node 22 UI. The UI container installs the locked npm dependencies and runs the Vite dev server. Open http://127.0.0.1:5173. The first request creates the tables. The browser calls relative `/imports` paths. Vite proxies them to the API, so the page does not embed an API hostname.

The API image sets `memory_limit=128M`. Upload limits in that image are 64 MB.

If port `5432` is already taken, publish Postgres on another port and use that same port for host commands:

```bash
DB_PUBLISH_PORT=5433 docker compose up
DB_PORT=5433 php bin/sync create-schema
```

## Web UI

1. Choose a CSV, such as `sample/enrolments_sample.csv`, and choose **Upload and preview**.
2. Filter by action and reason, then choose **Show rows**. Each request asks for one page of 20 rows. **Next page** follows `next_after`. **Previous page** goes back one cursor. The page does not keep the whole file.
3. Choose **Apply import** to write that preview session.
4. The table switches to the applied result, using the same filters and pagination.
5. **Download rejects.csv** saves the skip and conflict rows for that session, including the original CSV cells.

Uploading, loading, an empty page, a successful apply, and an API error each have their own message. The controls are ordinary form fields, buttons, and a link.

## CLI

The CLI uses the host database port. With the default Compose publish port, the commands below need no extra environment. If Postgres was published on another port, prefix them with `DB_PORT` set to that port.

Create the tables:

```bash
php bin/sync create-schema
```

The command is silent and can be run again. The API also creates the tables on its first request, so the UI does not need this command first.

Preview a file without writing enrolments, sessions, or staged rows:

```bash
php bin/sync import --file sample/enrolments_sample.csv --dry-run
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

Text is the default. Each line is `{line} {action} {reason}`. JSON is one compact object and has no trailing newline:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```

Apply a file:

```bash
php bin/sync import --file sample/enrolments_sample.csv --format=json
```

Errors go to stderr and the process exits 1. A dry run that fails before the first row prints no JSON.

## HTTP API

There is no authentication.

| Method | Path | Result |
|---|---|---|
| `POST` | `/imports` | `201` `{"session_id":"<uuid>"}` |
| `GET` | `/imports/{id}/rows` | Preview page |
| `POST` | `/imports/{id}/apply` | `200` `{"session_id":"<uuid>"}` |
| `GET` | `/imports/{id}/result` | Applied page, after that session has been applied |
| `GET` | `/imports/{id}/rejects.csv` | CSV of skip and conflict rows |

Upload a multipart field named `file`, or send the raw body as `text/csv` or `application/octet-stream`. A JSON body is rejected. The API does not accept a server filesystem path.

Page query parameters are `after` (default `0`), `limit` (default `100`, maximum `1000`), and optional `action` and `reason`. A page looks like:

```json
{"session_id":"<uuid>","rows":[{"line":1,"action":"create","reason":"ok"}],"next_after":20}
```

`next_after` is the last line when the page is full, and `null` when it is short. `action` is `create`, `update`, `unchanged`, `skip`, or `conflict`. `reason` is `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, or `duplicate_in_file`.

`rejects.csv` columns are the nine enrolment fields, then `line`, `action`, and `reason`. The enrolment cells are the uploaded text.

Errors are `{"error":"..."}`. Invalid input is `400`, an unknown session is `404`, a result read before apply is `409`, and a database failure is `500`.

## Tests

PHP tests use a database whose name ends in `_test`. They refuse to reset any other database. With Compose published on the default port `5432`:

```bash
DB_HOST=127.0.0.1 DB_PORT=5432 DB_NAME=sync_test DB_USER=sync DB_PASSWORD=sync vendor/bin/phpunit --configuration phpunit.xml.dist
```

If Compose was started with another `DB_PUBLISH_PORT`, set `DB_PORT` to that number instead.

UI tests do not need a database:

```bash
cd web && npm install && npm test
```

On an empty database, `sample/enrolments_sample.csv` previews as 32 creates, one invalid email, one missing field, and two role conflicts. Importing that file again leaves those 32 enrolments unchanged.
