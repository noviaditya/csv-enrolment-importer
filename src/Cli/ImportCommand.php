<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Import\ApplyOptions;
use EnrolmentSync\Import\Classifier;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewSink;
use EnrolmentSync\Log\EventLog;
use EnrolmentSync\Persistence\ApplyRepository;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\EnrolmentRepository;
use EnrolmentSync\Persistence\ImportLock;
use EnrolmentSync\Persistence\ImportRunRepository;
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

        $log = new EventLog(STDERR);
        $log->event('import.started', [
            'file' => $options->file,
            'format' => $options->format,
            'dry_run' => $options->dryRun,
        ]);

        $started = hrtime(true);

        try {
            $service = $this->service();
            if ($options->dryRun) {
                $sink = $this->sink($options->format);
                $summary = $service->preview($options->file, $sink);
            } else {
                $result = $service->apply($options->file, new ApplyOptions('cli'));
            }
        } catch (\Throwable $e) {
            $log->event('import.failed', [
                'exit_code' => 1,
                'error' => (new \ReflectionClass($e))->getShortName(),
            ]);
            throw $e;
        }

        if ($options->dryRun) {
            $log->event('import.preview.done', [
                'total' => $summary->total(),
                'by_action' => $summary->byAction(),
                'warnings' => count($summary->warnings()),
            ] + EventLog::runMetrics($started));
        } else {
            fwrite(STDOUT, $options->format === 'json'
                ? ApplyReport::json($result)
                : ApplyReport::text($result));
            $log->event('import.apply.done', [
                'run_id' => $result->runId,
                'applied' => $result->applied,
                'drift' => $result->drift,
            ] + EventLog::runMetrics($started));
        }

        return 0;
    }

    private function service(): ImportService
    {
        $db = new Db($this->config);

        return new ImportService(
            new EnrolmentRepository($db),
            new RowValidator(),
            new Classifier(),
            new ImportLock($db),
            new ApplyRepository($db),
            new ImportRunRepository($db),
        );
    }

    private function sink(string $format): PreviewSink
    {
        return $format === 'json'
            ? new JsonFormatter(STDOUT)
            : new TextFormatter(STDOUT);
    }
}
