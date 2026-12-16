<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\RowResult;

/**
 * Pure in-file precedence (CLS-02). A null result means the row is the first or
 * only row for its key, so the database stage decides.
 */
final class InFileClassifier
{
    public function __construct(private readonly FileAnalysis $analysis)
    {
    }

    public function decide(NormalisedRow $row): ?RowResult
    {
        if ($this->analysis->isConflict($row)) {
            return RowResult::forRow($row, Action::Conflict, Reason::RoleConflictInFile, [], [
                new Problem(
                    Reason::RoleConflictInFile,
                    'role',
                    'More than one role for this person and course in the file',
                ),
            ]);
        }

        if ($row->line !== $this->analysis->firstLine($row)) {
            if ($row->sourceUpdatedAt->getTimestamp() < $this->analysis->firstSourceTimestamp($row)) {
                return RowResult::forRow($row, Action::Skip, Reason::StaleSource, [], [
                    new Problem(Reason::StaleSource, 'source_updated_at', 'A later row has a newer source timestamp'),
                ]);
            }

            return RowResult::forRow($row, Action::Skip, Reason::DuplicateInFile, [], [
                new Problem(Reason::DuplicateInFile, 'email', 'A duplicate row for this person and course in the file'),
            ]);
        }

        return null;
    }
}
