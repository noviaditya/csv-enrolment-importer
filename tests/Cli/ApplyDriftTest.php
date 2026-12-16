<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Import\ApplyOptions;
use EnrolmentSync\Import\Classifier;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Persistence\ApplyRepository;
use EnrolmentSync\Persistence\Db;
use EnrolmentSync\Persistence\EnrolmentRepository;
use EnrolmentSync\Persistence\ImportLock;
use EnrolmentSync\Persistence\ImportRunRepository;
use EnrolmentSync\Tests\Support\TestDatabase;
use EnrolmentSync\Validate\RowValidator;
use PHPUnit\Framework\TestCase;

/**
 * Drives ImportService::apply with expectedCounts (APP-05, D-21).
 */
final class ApplyDriftTest extends TestCase
{
    protected function setUp(): void
    {
        TestDatabase::reset();
    }

    private static function samplePath(): string
    {
        return dirname(__DIR__) . '/Fixtures/sample.csv';
    }

    private static function service(): ImportService
    {
        $db = TestDatabase::db();

        return new ImportService(
            new EnrolmentRepository($db),
            new RowValidator(),
            new Classifier(),
            new ImportLock($db),
            new ApplyRepository($db),
            new ImportRunRepository($db),
        );
    }

    private static function persistedDrift(): ?string
    {
        $statement = TestDatabase::connection()->prepare(
            'SELECT counts->>\'drift\' FROM import_runs ORDER BY started_at DESC LIMIT 1'
        );
        $statement->execute();
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    public function testDriftIsFalseWhenTheExpectedCountsMatchWhatApplyFinds(): void
    {
        $expected = ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2];

        $result = self::service()->apply(
            self::samplePath(),
            new ApplyOptions('cli', null, $expected),
        );

        self::assertFalse($result->drift);
        self::assertSame('false', self::persistedDrift());
    }

    public function testDriftIsTrueWhenTheExpectedCountsDifferButTheApplyStillRuns(): void
    {
        $expected = ['create' => 31, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2];

        $result = self::service()->apply(
            self::samplePath(),
            new ApplyOptions('cli', null, $expected),
        );

        self::assertTrue($result->drift);
        self::assertSame(32, $result->applied['create']);
        self::assertSame('true', self::persistedDrift());

        $count = TestDatabase::connection()->prepare('SELECT count(*) FROM enrolments');
        $count->execute();
        self::assertSame(32, (int) $count->fetchColumn());
    }

    public function testDriftIsFalseWhenNoExpectedCountsAreSupplied(): void
    {
        $result = self::service()->apply(
            self::samplePath(),
            new ApplyOptions('cli'),
        );

        self::assertFalse($result->drift);
        self::assertSame('false', self::persistedDrift());
    }
}
