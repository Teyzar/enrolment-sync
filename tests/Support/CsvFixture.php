<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

final class CsvFixture
{
    /**
     * @param list<string> $headers
     * @param list<array<string, string>> $rows
     */
    public static function fromRows(array $headers, array $rows): string
    {
        $path = self::allocate();
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open a temporary CSV.');
        }

        try {
            self::writeRecord($handle, $headers);
            foreach ($rows as $row) {
                $line = [];
                foreach ($headers as $header) {
                    $line[] = $row[$header] ?? '';
                }
                self::writeRecord($handle, $line);
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    public static function write(string $contents): string
    {
        $path = self::allocate();
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Unable to write a temporary CSV.');
        }

        return $path;
    }

    public static function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }

    public static function allocate(): string
    {
        $directory = dirname(__DIR__, 2) . '/var';
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the temporary CSV directory.');
        }

        return $directory . '/fixture-' . bin2hex(random_bytes(8)) . '.csv';
    }

    /**
     * @param resource $handle
     * @param list<string> $fields
     */
    private static function writeRecord($handle, array $fields): void
    {
        $written = fputcsv($handle, $fields, ',', '"', '');
        if ($written === false) {
            throw new RuntimeException('Unable to write a CSV record.');
        }
    }
}
