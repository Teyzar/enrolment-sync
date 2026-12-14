<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Csv\CsvFileException;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\DatabaseConfig;
use EnrolmentSync\Database\EnrolmentSchema;
use EnrolmentSync\Import\EnrolmentApply;
use EnrolmentSync\Import\EnrolmentPreviewer;
use Throwable;

final class Application
{
    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    /**
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct($stdout = null, $stderr = null)
    {
        $this->stdout = $stdout ?? fopen('php://stdout', 'wb');
        $this->stderr = $stderr ?? fopen('php://stderr', 'wb');
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        try {
            $command = (new CommandParser())->parse($argv);
            if ($command->name === 'create-schema') {
                $this->createSchema();

                return 0;
            }

            $this->import($command);

            return 0;
        } catch (Throwable $error) {
            $this->writeError($error->getMessage());

            return 1;
        }
    }

    private function createSchema(): void
    {
        $pdo = (new ConnectionFactory())->open(DatabaseConfig::fromServer());
        (new EnrolmentSchema())->create($pdo);
    }

    private function import(ParsedCommand $command): void
    {
        $file = $command->file ?? '';
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            throw new CsvFileException(sprintf('Unable to read CSV file "%s".', $file));
        }

        $pdo = (new ConnectionFactory())->open(DatabaseConfig::fromServer());
        $previewer = new EnrolmentPreviewer($pdo);
        $printer = new ResultPrinter();
        if ($command->dryRun) {
            $printer->emit(
                $this->stdout,
                $previewer->eachWithoutPersisting($file),
                $command->format,
            );

            return;
        }

        $session = $previewer->prepare($file);
        $apply = new EnrolmentApply($pdo);
        $apply->apply($session->id);
        $printer->emit($this->stdout, $apply->each($session->id), $command->format);
    }

    private function writeError(string $message): void
    {
        $line = rtrim($message, "\r\n") . "\n";
        $offset = 0;
        $length = strlen($line);
        while ($offset < $length) {
            $written = fwrite($this->stderr, substr($line, $offset));
            if ($written === false || $written === 0) {
                return;
            }

            $offset += $written;
        }
    }
}
