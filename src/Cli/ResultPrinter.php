<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\ClassifiedRow;
use Generator;
use JsonException;
use RuntimeException;

/**
 * Writes import rows as they arrive. JSON is one compact object and is not
 * buffered as a PHP array. The opening bytes are written only after the first
 * row is available, so a failure before any row leaves stdout empty.
 */
final class ResultPrinter
{
    /**
     * @param resource $stream
     * @param Generator<ClassifiedRow> $rows
     */
    public function emit($stream, Generator $rows, string $format): void
    {
        if ($format === 'json') {
            $this->emitJson($stream, $rows);
            fflush($stream);

            return;
        }

        foreach ($rows as $row) {
            $this->writeAll(
                $stream,
                $row->line . ' ' . $row->action->value . ' ' . $row->reason->value . "\n",
            );
        }

        fflush($stream);
    }

    /**
     * @param resource $stream
     * @param Generator<ClassifiedRow> $rows
     */
    private function emitJson($stream, Generator $rows): void
    {
        $started = false;
        foreach ($rows as $row) {
            $this->writeAll($stream, $started ? ',' : '{"rows":[');
            $started = true;
            $this->writeAll($stream, $this->encode($row));
        }

        $this->writeAll($stream, $started ? ']}' : '{"rows":[]}');
    }

    private function encode(ClassifiedRow $row): string
    {
        try {
            $encoded = json_encode(
                [
                    'line' => $row->line,
                    'action' => $row->action->value,
                    'reason' => $row->reason->value,
                ],
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $error) {
            throw new RuntimeException('Unable to encode the import result.', 0, $error);
        }

        return $encoded;
    }

    /**
     * @param resource $stream
     */
    private function writeAll($stream, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write the import result.');
            }

            $offset += $written;
        }
    }
}
