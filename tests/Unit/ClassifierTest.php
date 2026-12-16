<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\NormalisedRow;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;
use EnrolmentSync\Import\Classifier;
use EnrolmentSync\Persistence\StoredEnrolment;
use PHPUnit\Framework\TestCase;

final class ClassifierTest extends TestCase
{
    private static function instant(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date . 'T00:00:00Z');
    }

    private function row(
        string $src,
        string $role = 'student',
        string $status = 'active',
        string $first = 'Ann',
    ): NormalisedRow {
        return new NormalisedRow(
            1,
            'a@example.com',
            $first,
            'Lee',
            'CS101',
            Role::from($role),
            Status::from($status),
            self::instant('2026-03-01'),
            self::instant('2026-11-01'),
            self::instant($src),
        );
    }

    private function stored(
        string $src,
        string $nameSrc,
        string $role = 'student',
        string $status = 'active',
        string $first = 'Ann',
    ): StoredEnrolment {
        return new StoredEnrolment(
            'a@example.com',
            'CS101',
            $first,
            'Lee',
            self::instant($nameSrc),
            Role::from($role),
            Status::from($status),
            self::instant('2026-03-01'),
            self::instant('2026-11-01'),
            self::instant($src),
        );
    }

    public function testNoStoredEnrolmentCreates(): void
    {
        $result = (new Classifier())->classify($this->row('2026-02-01'), null);

        self::assertSame(Action::Create, $result->action);
        self::assertSame(Reason::Ok, $result->reason);
    }

    public function testStoredNewerThanRowIsStaleSource(): void
    {
        $result = (new Classifier())->classify($this->row('2026-02-01'), $this->stored('2026-02-02', '2026-01-01'));

        self::assertSame(Action::Skip, $result->action);
        self::assertSame(Reason::StaleSource, $result->reason);
    }

    public function testIdenticalRowIsUnchanged(): void
    {
        $result = (new Classifier())->classify($this->row('2026-02-01'), $this->stored('2026-02-01', '2026-01-01'));

        self::assertSame(Action::Unchanged, $result->action);
        self::assertSame([], $result->changes);
    }

    public function testRoleAndSourceChangeIsUpdate(): void
    {
        $result = (new Classifier())->classify(
            $this->row('2026-02-05', 'teacher'),
            $this->stored('2026-02-01', '2026-01-01'),
        );

        self::assertSame(Action::Update, $result->action);
        self::assertSame(['role', 'source_updated_at'], array_keys($result->changes));
    }

    public function testEqualTimestampWithDifferentDataUpdates(): void
    {
        $result = (new Classifier())->classify(
            $this->row('2026-02-01', 'student', 'suspended'),
            $this->stored('2026-02-01', '2026-01-01'),
        );

        self::assertSame(Action::Update, $result->action);
        self::assertSame(['status'], array_keys($result->changes));
    }

    public function testOlderRowNeverChangesTheName(): void
    {
        $result = (new Classifier())->classify(
            $this->row('2026-02-05', 'student', 'active', 'Annie'),
            $this->stored('2026-02-01', '2026-03-01'),
        );

        self::assertSame(Action::Update, $result->action);
        self::assertSame(['source_updated_at'], array_keys($result->changes));
    }

    public function testRowNotOlderThanNameSourceListsNameChange(): void
    {
        $result = (new Classifier())->classify(
            $this->row('2026-02-05', 'student', 'active', 'Annie'),
            $this->stored('2026-02-01', '2026-01-01'),
        );

        self::assertSame(['first_name', 'source_updated_at'], array_keys($result->changes));
    }

    public function testClassifierIsDeterministic(): void
    {
        $classifier = new Classifier();
        $a = $classifier->classify($this->row('2026-02-05', 'teacher'), $this->stored('2026-02-01', '2026-01-01'));
        $b = $classifier->classify($this->row('2026-02-05', 'teacher'), $this->stored('2026-02-01', '2026-01-01'));

        self::assertEquals($a, $b);
    }
}
