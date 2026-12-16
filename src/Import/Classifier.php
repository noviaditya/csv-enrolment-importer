<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\RowResult;
use EnrolmentSync\Persistence\StoredEnrolment;

/**
 * Stored-versus-file comparison (CLS-03, CLS-05). Pure: no I/O, no clock. Apply
 * reuses this exact class in Phase 3 (CLS-04).
 */
final class Classifier
{
    public function classify(NormalisedRow $row, ?StoredEnrolment $stored): RowResult
    {
        if ($stored === null) {
            return RowResult::forRow($row, Action::Create, Reason::Ok);
        }

        if ($stored->sourceUpdatedAt > $row->sourceUpdatedAt) {
            return RowResult::forRow($row, Action::Skip, Reason::StaleSource, [], [
                new Problem(Reason::StaleSource, 'source_updated_at', 'The stored enrolment is newer'),
            ]);
        }

        $changes = $this->changes($row, $stored);

        if ($changes === []) {
            return RowResult::forRow($row, Action::Unchanged, Reason::Ok);
        }

        return RowResult::forRow($row, Action::Update, Reason::Ok, $changes);
    }

    /**
     * @return array<string, array{from: string, to: string}>
     */
    private function changes(NormalisedRow $row, StoredEnrolment $stored): array
    {
        $changes = [];

        if ($stored->nameSourceUpdatedAt <= $row->sourceUpdatedAt) {
            $this->diff($changes, 'first_name', $stored->firstName, $row->firstName);
            $this->diff($changes, 'last_name', $stored->lastName, $row->lastName);
        }

        $this->diff($changes, 'role', $stored->role->value, $row->role->value);
        $this->diff($changes, 'status', $stored->status->value, $row->status->value);
        $this->diff($changes, 'starts_at', self::iso($stored->startsAt), self::iso($row->startsAt));
        $this->diff($changes, 'ends_at', self::iso($stored->endsAt), self::iso($row->endsAt));
        $this->diff(
            $changes,
            'source_updated_at',
            self::iso($stored->sourceUpdatedAt),
            self::iso($row->sourceUpdatedAt),
        );

        return $changes;
    }

    /**
     * @param array<string, array{from: string, to: string}> $changes
     */
    private function diff(array &$changes, string $field, string $from, string $to): void
    {
        if ($from !== $to) {
            $changes[$field] = ['from' => $from, 'to' => $to];
        }
    }

    private static function iso(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
