<?php

declare(strict_types=1);

namespace EnrolmentSync\Validate;

use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;
use EnrolmentSync\Normalise\EmailNormaliser;
use EnrolmentSync\Normalise\InstitutionTime;
use EnrolmentSync\Normalise\NameNormaliser;

/**
 * Collect-all row validation (VAL-07, D-23). The `notes` cell is never read (S-02).
 */
final class RowValidator
{
    public function validate(CsvRow $csv): ValidationResult
    {
        $cells = $csv->cells;
        /** @var list<Problem> $problems */
        $problems = [];

        $email = $this->present($cells, 'email', $problems);
        $firstName = $this->present($cells, 'first_name', $problems);
        $lastName = $this->present($cells, 'last_name', $problems);
        $courseCode = $this->present($cells, 'course_code', $problems);
        $roleRaw = $this->present($cells, 'role', $problems);
        $startsRaw = $this->present($cells, 'starts_at', $problems);
        $endsRaw = $this->present($cells, 'ends_at', $problems);
        $statusRaw = $this->present($cells, 'status', $problems);
        $sourceRaw = $this->present($cells, 'source_updated_at', $problems);

        $emailNormalised = $email === null ? null : $this->email($email, $problems);
        $nameFirstNormalised = $firstName === null ? null : $this->name($firstName, 'first_name', $problems);
        $nameLastNormalised = $lastName === null ? null : $this->name($lastName, 'last_name', $problems);

        $role = $roleRaw === null ? null : $this->role($roleRaw, $problems);
        $status = $statusRaw === null ? null : $this->status($statusRaw, $problems);

        $startsAt = $startsRaw === null ? null : $this->date($startsRaw, 'starts_at', $problems);
        $endsAt = $endsRaw === null ? null : $this->date($endsRaw, 'ends_at', $problems);
        $sourceUpdatedAt = $sourceRaw === null ? null : $this->date($sourceRaw, 'source_updated_at', $problems);

        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            $problems[] = new Problem(
                Reason::EndsBeforeStart,
                'ends_at',
                'ends_at must not be before starts_at',
            );
        }

        $courseCodeNormalised = $courseCode === null ? null : strtoupper(trim($courseCode));

        $row = null;
        if (
            $problems === []
            && $emailNormalised !== null && $nameFirstNormalised !== null && $nameLastNormalised !== null
            && $courseCodeNormalised !== null && $role !== null && $status !== null
            && $startsAt !== null && $endsAt !== null && $sourceUpdatedAt !== null
        ) {
            $row = new NormalisedRow(
                $csv->line,
                $emailNormalised,
                $nameFirstNormalised,
                $nameLastNormalised,
                $courseCodeNormalised,
                $role,
                $status,
                $startsAt,
                $endsAt,
                $sourceUpdatedAt,
            );
        }

        return new ValidationResult(
            $csv->line,
            $row,
            $problems,
            $this->display($cells, 'email'),
            $this->display($cells, 'course_code'),
            $this->display($cells, 'role'),
        );
    }

    /**
     * @param array<string, string> $cells
     * @param list<Problem> $problems
     */
    private function present(array $cells, string $field, array &$problems): ?string
    {
        $value = $cells[$field] ?? '';
        if (trim($value) === '') {
            $problems[] = new Problem(Reason::MissingField, $field, sprintf('%s is required', $field));

            return null;
        }

        return $value;
    }

    /**
     * @param list<Problem> $problems
     */
    private function email(string $raw, array &$problems): ?string
    {
        $normalised = EmailNormaliser::normalise($raw);
        if ($normalised === null) {
            $problems[] = new Problem(Reason::InvalidEmail, 'email', 'email is not a valid address');

            return null;
        }

        return $normalised;
    }

    /**
     * @param list<Problem> $problems
     */
    private function name(string $raw, string $field, array &$problems): ?string
    {
        $normalised = NameNormaliser::normalise($raw);
        if ($normalised === '') {
            $problems[] = new Problem(Reason::MissingField, $field, sprintf('%s is required', $field));

            return null;
        }

        return $normalised;
    }

    /**
     * @param list<Problem> $problems
     */
    private function role(string $raw, array &$problems): ?Role
    {
        $role = Role::tryFrom(strtolower(trim($raw)));
        if ($role === null) {
            $problems[] = new Problem(
                Reason::InvalidValue,
                'role',
                'role must be one of student, teacher, assistant',
            );
        }

        return $role;
    }

    /**
     * @param list<Problem> $problems
     */
    private function status(string $raw, array &$problems): ?Status
    {
        $status = Status::tryFrom(strtolower(trim($raw)));
        if ($status === null) {
            $problems[] = new Problem(
                Reason::InvalidValue,
                'status',
                'status must be one of active, suspended',
            );
        }

        return $status;
    }

    /**
     * @param list<Problem> $problems
     */
    private function date(string $raw, string $field, array &$problems): ?\DateTimeImmutable
    {
        $utc = InstitutionTime::toUtc($raw);
        if ($utc === null) {
            $problems[] = new Problem(
                Reason::BadDate,
                $field,
                sprintf('%s must be a valid YYYY-MM-DDTHH:MM local time', $field),
            );
        }

        return $utc;
    }

    /**
     * @param array<string, string> $cells
     */
    private function display(array $cells, string $field): ?string
    {
        $value = trim($cells[$field] ?? '');

        return $value === '' ? null : $value;
    }
}
