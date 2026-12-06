<?php

declare(strict_types=1);

namespace App\Tests\Integration\Web;

use App\Realtime\AdminRequestsFeed;
use App\Tests\Support\RecordingHub;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class RealtimeWebTest extends WebApiTestCase
{
    private string $original = 'on';

    protected function setUp(): void
    {
        RecordingHub::reset();
        $original = $_ENV['TERRILDB_REALTIME'] ?? $_SERVER['TERRILDB_REALTIME'] ?? 'on';
        $this->original = \is_string($original) ? $original : 'on';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->setRealtime($this->original);
        parent::tearDown();
    }

    private function setRealtime(string $value): void
    {
        putenv('TERRILDB_REALTIME='.$value);
        $_ENV['TERRILDB_REALTIME'] = $_SERVER['TERRILDB_REALTIME'] = $value;
    }

    /**
     * @return array<mixed>
     */
    private function subscriberClaims(): array
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if (str_ends_with($cookie->getName(), 'mercure_access_token')) {
                self::assertTrue($cookie->isHttpOnly());
                self::assertSame('strict', $cookie->getSameSite());
                self::assertSame('/.well-known/mercure', $cookie->getPath());
                $parts = explode('.', (string) $cookie->getValue());
                self::assertCount(3, $parts);
                $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true, flags: \JSON_THROW_ON_ERROR);
                self::assertIsArray($claims);

                return $claims;
            }
        }
        self::fail('No Mercure authorization cookie.');
    }

    public function testAnAdministratorGetsAnAuthorizationToListenToTheirOwnTopicOnly(): void
    {
        $this->seedAndLogin('alice');

        $body = $this->call('GET', '/web/realtime');

        self::assertSame(200, $this->statusCode());
        self::assertSame(['enabled' => true, 'url' => '/.well-known/mercure', 'topic' => AdminRequestsFeed::TOPIC], $body);
        $claims = $this->subscriberClaims();
        $details = self::arrayOf($claims['authorization_details']);
        self::assertCount(1, $details);
        $grant = self::arrayOf($details[0]);
        self::assertSame(['subscribe'], $grant['actions']);
        self::assertSame([['match' => AdminRequestsFeed::TOPIC]], $grant['topics']);
        self::assertArrayHasKey('exp', $claims);
        self::assertSame('terrildb', $claims['iss']);
    }

    public function testNothingIsGrantedWhenRealtimeIsOff(): void
    {
        $this->setRealtime('off');
        $this->seedAndLogin('alice');

        $body = $this->call('GET', '/web/realtime');

        self::assertSame(200, $this->statusCode());
        self::assertSame(['enabled' => false], $body);
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    public function testAMemberAndAGuestGetNothing(): void
    {
        $this->call('GET', '/web/realtime');
        self::assertSame(401, $this->statusCode());

        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->seedAndLogin('carol');
        $this->call('GET', '/web/realtime');

        self::assertSame(403, $this->statusCode());
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
    }
}
