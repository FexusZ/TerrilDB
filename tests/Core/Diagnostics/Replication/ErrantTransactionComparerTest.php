<?php

declare(strict_types=1);

namespace App\Tests\Core\Diagnostics\Replication;

use App\Core\Connection\Engine;
use App\Core\Diagnostics\Availability;
use App\Core\Diagnostics\DiagnosticStatus;
use App\Core\Diagnostics\Replication\ErrantTransactionComparer;
use App\Core\Diagnostics\Replication\ExecutedGtids;
use PHPUnit\Framework\TestCase;

final class ErrantTransactionComparerTest extends TestCase
{
    private const S = '3e11fa47-71ca-11e1-9e33-c80aa9429562';
    private const R = '4f22eb58-82db-22f2-af44-d91bb0530673';

    private static function read(string $set): ExecutedGtids
    {
        return new ExecutedGtids(DiagnosticStatus::available(), $set);
    }

    public function testMySqlReplicaThatWroteOnItsOwnHasErrantTransactions(): void
    {
        $report = ErrantTransactionComparer::compare(
            Engine::MySql,
            self::read(self::S.':1-100'),
            self::read(self::S.':1-98,'.self::R.':1-3'),
        );

        self::assertTrue($report->status->isAvailable());
        self::assertNull($report->unavailableSide);
        self::assertSame(self::R.':1-3', $report->onlyOnReplica);
        self::assertSame(3, $report->onlyOnReplicaCount);
        self::assertSame(self::S.':99-100', $report->onlyOnSource);
        self::assertSame(2, $report->onlyOnSourceCount);
        self::assertTrue($report->hasErrant());
    }

    public function testAReplicaJustBehindIsNotErrant(): void
    {
        $report = ErrantTransactionComparer::compare(Engine::MySql, self::read(self::S.':1-100'), self::read(self::S.':1-90'));

        self::assertFalse($report->hasErrant());
        self::assertSame(10, $report->onlyOnSourceCount);
        self::assertSame(0, $report->onlyOnReplicaCount);
        self::assertSame('', $report->onlyOnReplica);
    }

    public function testMariaDbReplicaAheadInADomain(): void
    {
        $report = ErrantTransactionComparer::compare(Engine::MariaDb, self::read('0-1-100'), self::read('0-1-100,5-2-4'));

        self::assertSame('5-2-4', $report->onlyOnReplica);
        self::assertSame(4, $report->onlyOnReplicaCount);
        self::assertTrue($report->hasErrant());
        self::assertSame(0, $report->onlyOnSourceCount);
    }

    public function testAnUnreadableSideIsNamedAndNothingIsClaimed(): void
    {
        $denied = new ExecutedGtids(DiagnosticStatus::denied('REPLICATION CLIENT'), null);

        $report = ErrantTransactionComparer::compare(Engine::MySql, self::read(self::S.':1-5'), $denied);

        self::assertSame(Availability::PermissionDenied, $report->status->availability);
        self::assertSame('replica', $report->unavailableSide);
        self::assertNull($report->onlyOnReplica);
        self::assertFalse($report->hasErrant());
    }

    public function testTheSourceIsReportedFirstWhenBothAreUnreadable(): void
    {
        $off = new ExecutedGtids(DiagnosticStatus::disabled('gtid_off'), null);

        $report = ErrantTransactionComparer::compare(Engine::MySql, $off, $off);

        self::assertSame('source', $report->unavailableSide);
        self::assertSame('gtid_off', $report->status->reason);
    }

    public function testAnEngineWithoutGtidIsUnsupported(): void
    {
        $report = ErrantTransactionComparer::compare(Engine::PostgreSql, self::read(''), self::read(''));

        self::assertSame(Availability::Unsupported, $report->status->availability);
        self::assertSame('no_gtid', $report->status->reason);
    }

    public function testAMalformedSetIsReadAsUnreadableNotAsEmpty(): void
    {
        $report = ErrantTransactionComparer::compare(Engine::MySql, self::read('garbage'), self::read(self::S.':1-5'));

        self::assertSame(Availability::Unsupported, $report->status->availability);
        self::assertSame('gtid_unreadable', $report->status->reason);
        self::assertSame('source', $report->unavailableSide);
    }

    public function testLongSetsAreCutAndSaid(): void
    {
        $many = implode(',', array_map(static fn (int $i): string => \sprintf('%08x-0000-0000-0000-000000000000:1', $i), range(1, 60)));

        $report = ErrantTransactionComparer::compare(Engine::MySql, self::read(''), self::read($many));

        self::assertTrue($report->truncated);
        self::assertSame(60, $report->onlyOnReplicaCount);
        self::assertLessThanOrEqual(500, \strlen((string) $report->onlyOnReplica));
    }
}
