<?php

declare(strict_types=1);

namespace App\Tests\Core\Diagnostics\Replication;

use App\Core\Diagnostics\Replication\MariaDbGtidPosition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MariaDbGtidPositionTest extends TestCase
{
    public function testAnEmptyTextIsTheEmptyPosition(): void
    {
        $position = MariaDbGtidPosition::parse('');

        self::assertTrue($position->isEmpty());
        self::assertSame('', $position->toString());
    }

    public function testEntriesAreSortedByDomain(): void
    {
        self::assertSame('0-1-100,1-2-50', MariaDbGtidPosition::parse('1-2-50, 0-1-100')->toString());
    }

    public function testWhatTheReplicaHasBeyondTheSource(): void
    {
        $replica = MariaDbGtidPosition::parse('0-2-130,1-2-50,2-3-7');
        $source = MariaDbGtidPosition::parse('0-1-100,1-2-50');

        $ahead = $replica->aheadOf($source);

        self::assertSame('0-2-130,2-3-7', $ahead->toString());
        self::assertSame(30 + 7, $ahead->transactionCount());
    }

    public function testEqualOrBehindIsNothing(): void
    {
        $source = MariaDbGtidPosition::parse('0-1-100');

        self::assertTrue(MariaDbGtidPosition::parse('0-1-100')->aheadOf($source)->isEmpty());
        self::assertTrue(MariaDbGtidPosition::parse('0-1-90')->aheadOf($source)->isEmpty());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function garbage(): iterable
    {
        yield 'two parts' => ['0-1'];
        yield 'letters' => ['a-b-c'];
        yield 'mysql form' => ['3e11fa47-71ca-11e1-9e33-c80aa9429562:1-5'];
        yield 'negative' => ['0-1--5'];
        yield 'duplicate domain' => ['0-1-5,0-2-6'];
    }

    #[DataProvider('garbage')]
    public function testGarbageIsRefused(string $text): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MariaDbGtidPosition::parse($text);
    }
}
