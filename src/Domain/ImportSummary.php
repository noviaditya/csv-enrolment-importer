<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final class ImportSummary
{
    /** @var array<string, int> */
    private array $byAction = [];

    /** @var array<string, int> */
    private array $byReason = [];

    private int $total = 0;

    /** @var list<string> */
    private array $warnings = [];

    public function add(RowResult $result): void
    {
        $this->total++;
        $this->byAction[$result->action->value] = ($this->byAction[$result->action->value] ?? 0) + 1;
        $this->byReason[$result->reason->value] = ($this->byReason[$result->reason->value] ?? 0) + 1;
    }

    public function addWarning(string $warning): void
    {
        $this->warnings[] = $warning;
    }

    public function total(): int
    {
        return $this->total;
    }

    /**
     * @return array<string, int>
     */
    public function byAction(): array
    {
        return $this->byAction;
    }

    /**
     * @return array<string, int>
     */
    public function byReason(): array
    {
        return $this->byReason;
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }
}
