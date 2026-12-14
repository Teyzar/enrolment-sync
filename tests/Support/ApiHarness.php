<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Database\DatabaseConfig;
use RuntimeException;

final class ApiHarness
{
    /** @var resource|null */
    private $process = null;

    private function __construct(
        private readonly int $port,
        private readonly string $stdoutPath,
        private readonly string $stderrPath,
    ) {
    }

    /**
     * @param array<string, string> $overrides
     */
    public static function start(array $overrides = [], bool $reportPeak = false): self
    {
        $port = self::freePort();
        $directory = dirname(__DIR__, 2) . '/var';
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the API log directory.');
        }

        $stdoutPath = $directory . '/api-' . bin2hex(random_bytes(4)) . '.out';
        $stderrPath = $directory . '/api-' . bin2hex(random_bytes(4)) . '.err';
        $public = dirname(__DIR__, 2) . '/public';
        $command = [
            PHP_BINARY,
            '-d',
            'memory_limit=128M',
            '-d',
            'upload_max_filesize=64M',
            '-d',
            'post_max_size=64M',
            '-d',
            'display_errors=0',
            '-d',
            'max_execution_time=0',
            '-S',
            '127.0.0.1:' . $port,
            '-t',
            $public,
            $public . '/index.php',
        ];
        $environment = self::environment($overrides, $reportPeak);
        $process = proc_open(
            $command,
            [1 => ['file', $stdoutPath, 'w'], 2 => ['file', $stderrPath, 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $environment,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the API server.');
        }

        $harness = new self($port, $stdoutPath, $stderrPath);
        $harness->process = $process;
        $harness->waitUntilListening();

        return $harness;
    }

    public function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }

        proc_terminate($this->process);
        $deadline = microtime(true) + 2;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($this->process);
            if ($status['running'] !== true) {
                proc_close($this->process);
                $this->process = null;

                return;
            }

            usleep(50000);
        }

        proc_terminate($this->process, 9);
        proc_close($this->process);
        $this->process = null;
    }

    public function stderr(): string
    {
        $contents = is_file($this->stderrPath) ? file_get_contents($this->stderrPath) : '';

        return is_string($contents) ? $contents : '';
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: string, body: string}
     */
    public function request(
        string $method,
        string $path,
        array $headers = [],
        ?string $upload = null,
        string $mode = 'none',
        int $timeoutSeconds = 60,
    ): array {
        $bodyPath = tempnam(sys_get_temp_dir(), 'body');
        $headerPath = tempnam(sys_get_temp_dir(), 'hdr');
        if ($bodyPath === false || $headerPath === false) {
            throw new RuntimeException('Unable to store an API response.');
        }

        $command = [
            'curl',
            '-sS',
            '--max-time',
            (string) $timeoutSeconds,
            '-o',
            $bodyPath,
            '-D',
            $headerPath,
            '-X',
            $method,
        ];
        foreach ($headers as $header) {
            $command[] = '-H';
            $command[] = $header;
        }

        if ($mode === 'multipart') {
            $command[] = '-F';
            $command[] = 'file=@' . $upload . ';type=text/csv';
        } elseif ($mode === 'raw') {
            $command[] = '--data-binary';
            $command[] = '@' . $upload;
        }

        $command[] = 'http://127.0.0.1:' . $this->port . $path;
        $pipes = [];
        $process = proc_open($command, [2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to run curl.');
        }

        $curlError = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $body = file_get_contents($bodyPath);
        $responseHeaders = file_get_contents($headerPath);
        unlink($bodyPath);
        unlink($headerPath);
        if ($exitCode !== 0) {
            throw new RuntimeException(
                'curl failed: ' . (is_string($curlError) ? $curlError : '') . $this->stderr(),
            );
        }

        $headerText = is_string($responseHeaders) ? $responseHeaders : '';
        if (preg_match('/^HTTP\/\d+(?:\.\d+)?\s+(\d+)/m', $headerText, $matches) !== 1) {
            throw new RuntimeException('The API response had no status line.');
        }

        return [
            'status' => (int) $matches[1],
            'headers' => $headerText,
            'body' => is_string($body) ? $body : '',
        ];
    }

    private function waitUntilListening(): void
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client(
                'tcp://127.0.0.1:' . $this->port,
                $errno,
                $errstr,
                0.2,
            );
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }

            usleep(50000);
        }

        $this->stop();
        throw new RuntimeException('The API server did not start. ' . $this->stderr());
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($socket)) {
            throw new RuntimeException('Unable to reserve a local port.');
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr((string) strrchr((string) $name, ':'), 1);
        if ($port < 1) {
            throw new RuntimeException('Unable to reserve a local port.');
        }

        return $port;
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private static function environment(array $overrides, bool $reportPeak): array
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

        $config = DatabaseConfig::fromServer();
        $environment['DB_HOST'] = $config->host;
        $environment['DB_PORT'] = (string) $config->port;
        $environment['DB_NAME'] = $config->database;
        $environment['DB_USER'] = $config->user;
        $environment['DB_PASSWORD'] = $config->password;
        foreach ($overrides as $key => $value) {
            $environment[$key] = $value;
        }

        if ($reportPeak) {
            $environment['ENROLMENT_SYNC_REPORT_PEAK'] = '1';
        }

        return $environment;
    }
}
