<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Import\Classifier;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewSink;
use EnrolmentSync\Log\EventLog;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\EnrolmentRepository;
use EnrolmentSync\Validate\RowValidator;

final class ImportCommand
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param list<string> $args
     */
    public function run(array $args): int
    {
        $options = (new ArgumentParser())->parse($args);

        if (!$options->dryRun) {
            throw new UsageError('apply is not available yet');
        }

        $log = new EventLog(STDERR);
        $log->event('import.started', [
            'file' => $options->file,
            'format' => $options->format,
            'dry_run' => true,
        ]);

        $started = hrtime(true);

        try {
            $service = $this->service();
            $sink = $this->sink($options->format);
            $summary = $service->preview($options->file, $sink);
        } catch (\Throwable $e) {
            $log->event('import.failed', [
                'exit_code' => 1,
                'error' => (new \ReflectionClass($e))->getShortName(),
            ]);
            throw $e;
        }

        $log->event('import.preview.done', [
            'total' => $summary->total(),
            'by_action' => $summary->byAction(),
            'warnings' => count($summary->warnings()),
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
        ]);

        return 0;
    }

    private function service(): ImportService
    {
        return new ImportService(
            new EnrolmentRepository(new Db($this->config)),
            new RowValidator(),
            new Classifier(),
        );
    }

    private function sink(string $format): PreviewSink
    {
        return $format === 'json'
            ? new JsonFormatter(STDOUT)
            : new TextFormatter(STDOUT);
    }
}
