<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use Generator;

/**
 * Reads CSV records one at a time. Callers must not accumulate the yielded rows
 * if the file can be large.
 */
final readonly class StreamingCsvReader
{
    /**
     * @param list<string> $requiredHeaders
     */
    public function __construct(private array $requiredHeaders)
    {
    }

    /**
     * @return Generator<CsvRow>
     */
    public function read(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new CsvFileException(sprintf('Unable to read CSV file "%s".', $path));
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new CsvFileException(sprintf('Unable to read CSV file "%s".', $path));
        }

        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if ($header === false) {
                throw new InvalidCsvHeaderException('CSV header is missing.');
            }

            $indexes = $this->headerIndexes($header);
            $line = 0;
            while (true) {
                $record = fgetcsv($handle, null, ',', '"', '');
                if ($record === false) {
                    break;
                }

                $line++;
                $columns = [];
                foreach ($indexes as $name => $index) {
                    $value = $record[$index] ?? '';
                    $columns[$name] = is_string($value) ? $value : '';
                }

                yield new CsvRow($line, $columns);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int, string|null> $header
     * @return array<string, int>
     */
    private function headerIndexes(array $header): array
    {
        $wanted = [];
        foreach ($this->requiredHeaders as $headerName) {
            $wanted[strtolower($headerName)] = $headerName;
        }

        $indexes = [];
        foreach ($header as $index => $label) {
            if (!is_string($label)) {
                continue;
            }

            if ($index === 0) {
                $label = preg_replace('/^\xEF\xBB\xBF/', '', $label) ?? $label;
            }

            $lookup = strtolower(trim($label));
            if ($lookup === '' || !isset($wanted[$lookup])) {
                continue;
            }

            $canonical = $wanted[$lookup];
            if (isset($indexes[$canonical])) {
                throw new InvalidCsvHeaderException(sprintf('Duplicate CSV column "%s".', $canonical));
            }

            $indexes[$canonical] = (int) $index;
        }

        $missing = [];
        foreach ($this->requiredHeaders as $headerName) {
            if (!isset($indexes[$headerName])) {
                $missing[] = $headerName;
            }
        }

        if ($missing !== []) {
            throw new InvalidCsvHeaderException(
                'CSV is missing required columns: ' . implode(', ', $missing),
            );
        }

        return $indexes;
    }
}
