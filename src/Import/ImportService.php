<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Csv\FileError;
use EnrolmentSync\Csv\RowLimit;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Persistence\ApplyRepository;
use EnrolmentSync\Persistence\DatabaseUnavailable;
use EnrolmentSync\Persistence\EnrolmentRepository;
use EnrolmentSync\Persistence\ImportLock;
use EnrolmentSync\Persistence\ImportRunRepository;
use EnrolmentSync\Validate\RowValidator;

/**
 * One classification path shared by preview and apply (CLS-04).
 * classifyStream is transaction-free; preview wraps it in a read-only one and
 * apply wraps it in a locked read-write one.
 */
final class ImportService
{
    private const BATCH = 1000;

    public function __construct(
        private readonly EnrolmentRepository $repository,
        private readonly RowValidator $validator,
        private readonly Classifier $classifier,
        private readonly ?ImportLock $lock = null,
        private readonly ?ApplyRepository $apply = null,
        private readonly ?ImportRunRepository $runs = null,
    ) {
    }

    /**
     * Two passes: pass 1 builds the compact analysis, pass 2 applies in-file
     * precedence and sends only first/only rows to the database stage.
     * Never calls beginReadOnly, rollback, commit or $sink->finish().
     */
    public function classifyStream(string $path, PreviewSink $sink): ImportSummary
    {
        $summary = new ImportSummary();

        $pass1 = new CsvReader($path);
        $analysis = (new FileAnalyser())->analyse($pass1, $this->validator);
        foreach ($pass1->warnings() as $warning) {
            $summary->addWarning($warning);
        }

        $inFile = new InFileClassifier($analysis);
        $pass2 = new CsvReader($path);
        /** @var list<array{result: ?RowResult, row: ?NormalisedRow}> $buffer */
        $buffer = [];

        foreach ($pass2->rows() as $csvRow) {
            $buffer[] = $this->stage($csvRow, $inFile);
            if (count($buffer) >= self::BATCH) {
                $this->flush($buffer, $sink, $summary);
            }
        }

        $this->flush($buffer, $sink, $summary);

        return $summary;
    }

    public function preview(string $path, PreviewSink $sink): ImportSummary
    {
        // Preflight: advance a reader once so a bad path or header raises FileError
        // before any database connection (FileError wins over DatabaseUnavailable).
        $preflight = (new CsvReader($path))->rows();
        $preflight->valid();

        RowLimit::assertWithin($path);

        $this->repository->beginReadOnly();

        try {
            $summary = $this->classifyStream($path, $sink);
        } finally {
            $this->repository->rollback();
        }

        $sink->finish($summary);

        return $summary;
    }

    /**
     * Locked, atomic apply: classifies through the same classifyStream, stages
     * create/update rows in a temp table, upserts people then enrolments in
     * windows, records the audit row and commits. Skip and conflict rows are
     * never staged (APP-01, D-11).
     */
    public function apply(string $path, ApplyOptions $options): ApplyResult
    {
        $started = hrtime(true);
        $startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $fileName = $options->fileName ?? basename($path);
        $sha256 = hash_file('sha256', $path);
        if ($sha256 === false) {
            throw FileError::because(sprintf('File could not be read: %s', $path));
        }

        RowLimit::assertWithin($path);

        $pdo = $this->repository->pdo();
        $pdo->beginTransaction();

        try {
            $this->lock()->acquire();
            $applyRepository = $this->applyRepository();
            $applyRepository->beginStage();

            $sink = new class ($applyRepository) implements PreviewSink {
                public function __construct(private readonly ApplyRepository $apply)
                {
                }

                public function accept(RowResult $result): void
                {
                    if ($result->row === null) {
                        return;
                    }
                    if ($result->action === Action::Create || $result->action === Action::Update) {
                        $expectsEnrolmentWrite = $result->action === Action::Create
                            || array_diff_key($result->changes, ['first_name' => 1, 'last_name' => 1]) !== [];
                        $this->apply->stage($result->line, $result->row, $expectsEnrolmentWrite);
                    }
                }

                public function finish(ImportSummary $summary): void
                {
                }
            };

            $summary = $this->classifyStream($path, $sink);
            $applyRepository->finishStaging();
            $written = $applyRepository->applyStaged();

            if ($written['enrolments'] < $applyRepository->expectedEnrolmentWrites()) {
                throw ApplyFailed::becauseIntegrityCheck();
            }

            $client = $this->clientCounts($summary->byAction());
            $drift = Drift::between($options->expectedCounts, $client);
            $runId = $this->runRepository()->recordCompleted(
                $options->channel,
                $fileName,
                $sha256,
                $startedAt,
                $client,
                $drift,
            );

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $this->recordFailure($e, $options->channel, $fileName, $sha256, $startedAt);

            throw $this->translateFailure($e);
        }

        return new ApplyResult(
            $runId,
            $client,
            $drift,
            (int) round((hrtime(true) - $started) / 1_000_000),
        );
    }

    /**
     * @return array{result: ?RowResult, row: ?NormalisedRow}
     */
    private function stage(CsvRow $csvRow, InFileClassifier $inFile): array
    {
        $validation = $this->validator->validate($csvRow);
        if (!$validation->isValid() || $validation->row === null) {
            return ['result' => RowResult::rejected($validation), 'row' => null];
        }

        $row = $validation->row;
        $decided = $inFile->decide($row);

        return ['result' => $decided, 'row' => $decided === null ? $row : null];
    }

    /**
     * @param list<array{result: ?RowResult, row: ?NormalisedRow}> $buffer
     */
    private function flush(array &$buffer, PreviewSink $sink, ImportSummary $summary): void
    {
        $pending = [];
        $keys = [];
        foreach ($buffer as $entry) {
            if ($entry['row'] !== null) {
                $keys[] = ['email' => $entry['row']->email, 'course' => $entry['row']->courseCode];
            }
        }

        $stored = $this->repository->findStored($keys);

        foreach ($buffer as $entry) {
            if ($entry['result'] !== null) {
                $pending[] = $entry['result'];
                continue;
            }
            $row = $entry['row'];
            if ($row !== null) {
                $key = $row->email . "\0" . $row->courseCode;
                $pending[] = $this->classifier->classify($row, $stored[$key] ?? null);
            }
        }

        foreach ($pending as $result) {
            $sink->accept($result);
            $summary->add($result);
        }

        $buffer = [];
    }

    /**
     * @param array<string, int> $byAction
     * @return array{create: int, update: int, unchanged: int, skipped: int, conflict: int}
     */
    private function clientCounts(array $byAction): array
    {
        return [
            'create' => $byAction['create'] ?? 0,
            'update' => $byAction['update'] ?? 0,
            'unchanged' => $byAction['unchanged'] ?? 0,
            'skipped' => $byAction['skip'] ?? 0,
            'conflict' => $byAction['conflict'] ?? 0,
        ];
    }

    private function translateFailure(\Throwable $e): \Throwable
    {
        if ($e instanceof ImportInProgress || $e instanceof DatabaseUnavailable) {
            return $e;
        }
        if ($e instanceof FileError) {
            return $e;
        }
        if ($e instanceof \PDOException) {
            $sqlState = is_string($e->getCode()) ? $e->getCode() : '';
            if (str_starts_with($sqlState, '08')) {
                return DatabaseUnavailable::because($e);
            }

            return ApplyFailed::becauseSqlState($sqlState !== '' ? $sqlState : 'HY000');
        }
        if ($e instanceof ApplyFailed) {
            return $e;
        }

        return $e;
    }

    private function recordFailure(
        \Throwable $e,
        string $channel,
        string $fileName,
        string $sha256,
        \DateTimeImmutable $startedAt,
    ): void {
        if ($e instanceof ImportInProgress || $e instanceof DatabaseUnavailable) {
            return;
        }

        $safeError = match (true) {
            $e instanceof ApplyFailed => $e->getMessage() . ' ' . $e->detail(),
            $e instanceof FileError => $e->getMessage(),
            $e instanceof \PDOException => ApplyFailed::MESSAGE . ' ' . $this->translateFailure($e)->getMessage(),
            default => null,
        };

        if ($safeError === null) {
            return;
        }

        try {
            $this->runRepository()->recordFailed($channel, $fileName, $sha256, $startedAt, $safeError);
        } catch (\Throwable) {
            // The original error is the one reported; the audit insert must not mask it.
        }
    }

    private function lock(): ImportLock
    {
        if ($this->lock === null) {
            throw new \LogicException('ImportLock is required for apply');
        }

        return $this->lock;
    }

    private function applyRepository(): ApplyRepository
    {
        if ($this->apply === null) {
            throw new \LogicException('ApplyRepository is required for apply');
        }

        return $this->apply;
    }

    private function runRepository(): ImportRunRepository
    {
        if ($this->runs === null) {
            throw new \LogicException('ImportRunRepository is required for apply');
        }

        return $this->runs;
    }
}
