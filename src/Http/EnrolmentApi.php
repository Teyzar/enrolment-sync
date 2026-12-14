<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Database\DatabaseException;
use EnrolmentSync\Database\EnrolmentSchema;
use EnrolmentSync\Import\ClassifiedRow;
use EnrolmentSync\Import\EnrolmentApply;
use EnrolmentSync\Import\EnrolmentColumns;
use EnrolmentSync\Import\EnrolmentPreviewer;
use EnrolmentSync\Import\PreviewAction;
use EnrolmentSync\Import\PreviewReason;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Small HTTP front for the shared import core.
 *
 * Uploads are file contents, written to a temporary file when the body is raw,
 * then streamed by the previewer. Responses page at most 1000 rows.
 */
final class EnrolmentApi
{
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-'
        . '[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function handle(): void
    {
        if (getenv('ENROLMENT_SYNC_REPORT_PEAK') === '1') {
            register_shutdown_function(static function (): void {
                self::writeStderr('peak_bytes=' . memory_get_peak_usage(true) . "\n");
            });
        }

        try {
            $this->dispatch();
        } catch (HttpException $error) {
            $this->fail($error->status, $error->getMessage());
        } catch (InvalidArgumentException | CsvException $error) {
            $this->fail(400, $error->getMessage());
        } catch (DatabaseException $error) {
            $this->fail($this->databaseStatus($error), $error->getMessage());
        } catch (Throwable $error) {
            self::writeStderr($error::class . ': ' . $error->getMessage() . "\n");
            $this->fail(500, 'The import service failed.');
        }
    }

    private function dispatch(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        if ($method === 'POST' && $path === '/imports') {
            $this->createPreview();

            return;
        }

        if (preg_match('#^/imports/(' . self::UUID . ')/apply$#', $path, $matches) === 1) {
            if ($method !== 'POST') {
                throw new HttpException(405, 'Method not allowed.');
            }

            $this->applyImport($matches[1]);

            return;
        }

        if (preg_match('#^/imports/(' . self::UUID . ')/(rows|result|rejects\.csv)$#', $path, $matches) === 1) {
            if ($method !== 'GET') {
                throw new HttpException(405, 'Method not allowed.');
            }

            if ($matches[2] === 'rows') {
                $this->previewRows($matches[1]);

                return;
            }

            if ($matches[2] === 'result') {
                $this->resultRows($matches[1]);

                return;
            }

            $this->rejects($matches[1]);

            return;
        }

        if (preg_match('#^/imports/([^/]+)/(?:apply|rows|result|rejects\.csv)$#', $path, $matches) === 1) {
            $this->sessionId($matches[1]);
            throw new HttpException(405, 'Method not allowed.');
        }

        throw new HttpException(404, 'Not found.');
    }

    private function createPreview(): void
    {
        [$path, $remove] = $this->uploadedCsv();

        try {
            $session = (new EnrolmentPreviewer($this->database()))->prepare($path);
        } finally {
            if ($remove && is_file($path)) {
                unlink($path);
            }
        }

        $this->logImport('preview', $session->id);
        $this->json(201, ['session_id' => $session->id]);
    }

    private function previewRows(string $sessionId): void
    {
        [$after, $limit, $action, $reason] = $this->pageQuery();
        $rows = (new EnrolmentPreviewer($this->database()))->page(
            $sessionId,
            $after,
            $limit,
            $action,
            $reason,
        );
        $this->json(200, $this->pageBody($sessionId, $rows, $limit));
    }

    private function resultRows(string $sessionId): void
    {
        [$after, $limit, $action, $reason] = $this->pageQuery();
        $rows = (new EnrolmentApply($this->database()))->page(
            $sessionId,
            $after,
            $limit,
            $action,
            $reason,
        );
        $this->json(200, $this->pageBody($sessionId, $rows, $limit));
    }

    private function applyImport(string $sessionId): void
    {
        (new EnrolmentApply($this->database()))->apply($sessionId);
        $this->logImport('apply', $sessionId);
        $this->json(200, ['session_id' => $sessionId]);
    }

    private function rejects(string $sessionId): void
    {
        $previewer = new EnrolmentPreviewer($this->database());
        $previewer->page($sessionId, 0, 1);
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new HttpException(500, 'The import service failed.');
        }

        try {
            $this->csvRow($output, [...EnrolmentColumns::REQUIRED, 'line', 'action', 'reason']);
            foreach ($previewer->eachRejected($sessionId) as $row) {
                $fields = [];
                foreach (EnrolmentColumns::REQUIRED as $name) {
                    $fields[] = $row->columns[$name] ?? '';
                }

                $fields[] = (string) $row->line;
                $fields[] = $row->action->value;
                $fields[] = $row->reason->value;
                $this->csvRow($output, $fields);
            }
        } finally {
            fclose($output);
        }
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function uploadedCsv(): array
    {
        if (isset($_FILES['file'])) {
            return [$this->multipartCsv(), false];
        }

        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($type === 'text/csv' || $type === 'application/octet-stream') {
            return [$this->bodyToTempFile(), true];
        }

        throw new HttpException(
            400,
            'Upload a CSV file in the file field or as a text/csv request body.',
        );
    }

    private function multipartCsv(): string
    {
        $file = $_FILES['file'];
        if (!is_array($file)) {
            throw new HttpException(400, 'Upload a CSV file in the file field.');
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpException(400, 'The uploaded CSV is too large.');
        }

        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new HttpException(400, 'Upload a CSV file in the file field.');
        }

        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpException(400, 'The CSV upload failed.');
        }

        $temporary = $file['tmp_name'] ?? '';
        if (!is_string($temporary) || !is_uploaded_file($temporary)) {
            throw new HttpException(400, 'Upload a CSV file in the file field.');
        }

        return $temporary;
    }

    private function bodyToTempFile(): string
    {
        $input = fopen('php://input', 'rb');
        if ($input === false) {
            throw new HttpException(400, 'The CSV upload failed.');
        }

        $path = tempnam(sys_get_temp_dir(), 'enrol');
        if ($path === false) {
            fclose($input);
            throw new HttpException(500, 'The import service failed.');
        }

        $output = fopen($path, 'wb');
        if ($output === false) {
            fclose($input);
            unlink($path);
            throw new HttpException(500, 'The import service failed.');
        }

        try {
            $copied = stream_copy_to_stream($input, $output);
            if ($copied === false) {
                throw new HttpException(400, 'The CSV upload failed.');
            }
        } catch (Throwable $error) {
            fclose($input);
            fclose($output);
            unlink($path);
            throw $error;
        }

        fclose($input);
        fclose($output);

        return $path;
    }

    /**
     * @return array{0: int, 1: int, 2: ?PreviewAction, 3: ?PreviewReason}
     */
    private function pageQuery(): array
    {
        return [
            $this->queryInt('after', 0),
            $this->queryInt('limit', 100),
            $this->actionFilter(),
            $this->reasonFilter(),
        ];
    }

    private function queryInt(string $name, int $default): int
    {
        if (!isset($_GET[$name]) || $_GET[$name] === '') {
            return $default;
        }

        $value = $_GET[$name];
        if (!is_string($value) || preg_match('/^\d+$/', $value) !== 1) {
            throw new HttpException(400, $name . ' must be a whole number.');
        }

        return (int) $value;
    }

    private function actionFilter(): ?PreviewAction
    {
        $value = $this->queryString('action');
        if ($value === null) {
            return null;
        }

        $action = PreviewAction::tryFrom($value);
        if ($action === null) {
            throw new HttpException(400, 'Action must be create, update, unchanged, skip, or conflict.');
        }

        return $action;
    }

    private function reasonFilter(): ?PreviewReason
    {
        $value = $this->queryString('reason');
        if ($value === null) {
            return null;
        }

        $reason = PreviewReason::tryFrom($value);
        if ($reason === null) {
            throw new HttpException(400, 'Reason is not one of the import reason codes.');
        }

        return $reason;
    }

    private function queryString(string $name): ?string
    {
        if (!isset($_GET[$name]) || $_GET[$name] === '') {
            return null;
        }

        $value = $_GET[$name];
        if (!is_string($value)) {
            throw new HttpException(400, $name . ' must be a single value.');
        }

        return $value;
    }

    private function sessionId(string $value): string
    {
        if (preg_match('/^' . self::UUID . '$/', $value) !== 1) {
            throw new HttpException(400, 'Import session id must be a UUID.');
        }

        return $value;
    }

    private function database(): PDO
    {
        $pdo = (new ConnectionFactory())->open(DatabaseConfig::fromServer());
        (new EnrolmentSchema())->create($pdo);

        return $pdo;
    }

    private function databaseStatus(DatabaseException $error): int
    {
        return match ($error->getMessage()) {
            'Import session was not found.' => 404,
            'Import session has not been applied.' => 409,
            default => 500,
        };
    }

    /**
     * @param list<ClassifiedRow> $rows
     * @return array{session_id: string, rows: list<array{line: int, action: string, reason: string}>, next_after: ?int}
     */
    private function pageBody(string $sessionId, array $rows, int $limit): array
    {
        $payload = [];
        $last = null;
        foreach ($rows as $row) {
            $payload[] = [
                'line' => $row->line,
                'action' => $row->action->value,
                'reason' => $row->reason->value,
            ];
            $last = $row->line;
        }

        return [
            'session_id' => $sessionId,
            'rows' => $payload,
            'next_after' => count($rows) === $limit ? $last : null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(int $status, array $payload): void
    {
        if (headers_sent()) {
            return;
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function fail(int $status, string $message): void
    {
        $this->json($status, ['error' => $message]);
    }

    private function logImport(string $event, string $sessionId): void
    {
        $encoded = json_encode([
            'batch_origin' => '0ba22bdb',
            'event' => $event,
            'session_id' => $sessionId,
        ], JSON_THROW_ON_ERROR);
        self::writeStderr($encoded . "\n");
    }

    private static function writeStderr(string $line): void
    {
        $stream = fopen('php://stderr', 'wb');
        if ($stream === false) {
            return;
        }

        fwrite($stream, $line);
        fclose($stream);
    }

    /**
     * @param resource $output
     * @param list<string> $fields
     */
    private function csvRow($output, array $fields): void
    {
        $written = fputcsv($output, $fields, ',', '"', '');
        if ($written === false) {
            throw new HttpException(500, 'The import service failed.');
        }
    }
}
