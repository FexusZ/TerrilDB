<?php

declare(strict_types=1);

namespace App\Tests\Core\Diagnostics\Replication;

use App\Core\Diagnostics\Replication\MySqlGtidSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySqlGtidSetTest extends TestCase
{
    private const A = '3e11fa47-71ca-11e1-9e33-c80aa9429562';
    private const B = '4f22eb58-82db-22f2-af44-d91bb0530673';

    public function testAnEmptyTextIsTheEmptySet(): void
    {
        $set = MySqlGtidSet::parse('');

        self::assertTrue($set->isEmpty());
        self::assertSame(0, $set->transactionCount());
        self::assertSame('', $set->toString());
    }

    public function testIntervalsAreMergedAndSorted(): void
    {
        $set = MySqlGtidSet::parse(self::A.':7-9:1-3:4:20');

        self::assertSame(self::A.':1-4:7-9:20', $set->toString());
        self::assertSame(4 + 3 + 1, $set->transactionCount());
    }

    public function testNewlinesAndCaseAreTolerated(): void
    {
        $set = MySqlGtidSet::parse(strtoupper(self::A).":1-5,\n".self::B.':1-2');

        self::assertSame(self::A.':1-5,'.self::B.':1-2', $set->toString());
    }

    public function testSubtractKeepsWhatTheOtherLacks(): void
    {
        $replica = MySqlGtidSet::parse(self::A.':1-10,'.self::B.':1-3');
        $source = MySqlGtidSet::parse(self::A.':1-6:9');

        $only = $replica->subtract($source);

        self::assertSame(self::A.':7-8:10,'.self::B.':1-3', $only->toString());
        self::assertSame(2 + 1 + 3, $only->transactionCount());
        self::assertTrue($source->subtract($source)->isEmpty());
    }

    public function testSubtractingAnUnknownServerChangesNothing(): void
    {
        $set = MySqlGtidSet::parse(self::A.':1-5');

        self::assertSame(self::A.':1-5', $set->subtract(MySqlGtidSet::parse(self::B.':1-5'))->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function garbage(): iterable
    {
        yield 'not a uuid' => ['abc:1-5'];
        yield 'no interval' => [self::A];
        yield 'reversed interval' => [self::A.':5-1'];
        yield 'zero' => [self::A.':0-3'];
        yield 'letters' => [self::A.':a-b'];
        yield 'mariadb form' => ['0-1-100'];
    }

    #[DataProvider('garbage')]
    public function testGarbageIsRefused(string $text): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MySqlGtidSet::parse($text);
    }
}
