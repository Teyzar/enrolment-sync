<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use InvalidArgumentException;

final class CommandParser
{
    private const string USAGE = <<<'TXT'
        Usage: php bin/sync create-schema
               php bin/sync import --file <csv> [--dry-run] [--format=json|text]
        TXT;

    /**
     * @param list<string> $argv
     */
    public function parse(array $argv): ParsedCommand
    {
        $arguments = array_slice($argv, 1);
        if ($arguments === []) {
            throw new InvalidArgumentException(self::USAGE);
        }

        $command = array_shift($arguments);
        if ($command === 'create-schema') {
            if ($arguments !== []) {
                throw new InvalidArgumentException("create-schema does not accept arguments.\n" . self::USAGE);
            }

            return new ParsedCommand('create-schema');
        }

        if ($command !== 'import') {
            throw new InvalidArgumentException('Unknown command "' . $command . "\".\n" . self::USAGE);
        }

        return $this->parseImport($arguments);
    }

    /**
     * @param list<string> $arguments
     */
    private function parseImport(array $arguments): ParsedCommand
    {
        $file = null;
        $dryRun = false;
        $format = null;

        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if ($argument === '--dry-run') {
                if ($dryRun) {
                    throw new InvalidArgumentException("Option --dry-run was given more than once.\n" . self::USAGE);
                }

                $dryRun = true;
                continue;
            }

            if ($argument === '--file') {
                $file = $this->assignOnce($file, $this->optionValue($arguments, '--file'), '--file');
                continue;
            }

            if (str_starts_with($argument, '--file=')) {
                $file = $this->assignOnce($file, substr($argument, strlen('--file=')), '--file');
                continue;
            }

            if ($argument === '--format') {
                $format = $this->format($this->optionValue($arguments, '--format'), $format);
                continue;
            }

            if (str_starts_with($argument, '--format=')) {
                $format = $this->format(substr($argument, strlen('--format=')), $format);
                continue;
            }

            throw new InvalidArgumentException('Unknown option "' . $argument . "\".\n" . self::USAGE);
        }

        if ($file === null) {
            throw new InvalidArgumentException("Option --file is required.\n" . self::USAGE);
        }

        return new ParsedCommand('import', $file, $dryRun, $format ?? 'text');
    }

    /**
     * @param list<string> $arguments
     */
    private function optionValue(array &$arguments, string $name): string
    {
        $value = array_shift($arguments);
        if ($value === null || $value === '' || str_starts_with($value, '--')) {
            throw new InvalidArgumentException('Option ' . $name . " requires a value.\n" . self::USAGE);
        }

        return $value;
    }

    private function assignOnce(?string $current, string $value, string $name): string
    {
        if ($current !== null) {
            throw new InvalidArgumentException('Option ' . $name . " was given more than once.\n" . self::USAGE);
        }

        if ($value === '') {
            throw new InvalidArgumentException('Option ' . $name . " requires a value.\n" . self::USAGE);
        }

        return $value;
    }

    private function format(string $value, ?string $current): string
    {
        if ($current !== null) {
            throw new InvalidArgumentException("Option --format was given more than once.\n" . self::USAGE);
        }

        if ($value !== 'json' && $value !== 'text') {
            throw new InvalidArgumentException("Format must be json or text.\n" . self::USAGE);
        }

        return $value;
    }
}
