<?php

declare(strict_types=1);

namespace App\Tests\Realtime;

use App\Realtime\AdminRequestsFeed;
use App\Tests\Support\RecordingHub;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

final class AdminRequestsFeedTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingHub::reset();
    }

    private function logger(): RecordingLogger
    {
        return new RecordingLogger();
    }

    public function testTellsTheAdministratorsOnAPrivateTopicWithoutAnyDetail(): void
    {
        $feed = new AdminRequestsFeed(new RecordingHub(), $this->logger(), true);

        $feed->changed();

        self::assertCount(1, RecordingHub::$updates);
        $update = RecordingHub::$updates[0];
        self::assertSame([AdminRequestsFeed::TOPIC], $update->getTopics());
        self::assertTrue($update->isPrivate());
        self::assertSame('{"type":"changed"}', $update->getData());
    }

    public function testDoesNothingWhenRealtimeIsOff(): void
    {
        $feed = new AdminRequestsFeed(new RecordingHub(), $this->logger(), false);

        $feed->changed();

        self::assertSame([], RecordingHub::$updates);
    }

    public function testAHubThatIsDownNeverBreaksTheAction(): void
    {
        $logger = $this->logger();
        RecordingHub::$failing = true;

        (new AdminRequestsFeed(new RecordingHub(), $logger, true))->changed();

        self::assertCount(1, $logger->messages);
    }
}
