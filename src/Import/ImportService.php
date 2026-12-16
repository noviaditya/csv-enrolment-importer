<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Persistence\EnrolmentRepository;
use EnrolmentSync\Validate\RowValidator;

/**
 * One classification path shared by preview and (Phase 3) apply (CLS-04).
 * classifyStream is transaction-free; preview wraps it in a read-only one.
 */
final class ImportService
{
    private const BATCH = 1000;

    public function __construct(
        private readonly EnrolmentRepository $repository,
        private readonly RowValidator $validator,
        private readonly Classifier $classifier,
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
}
