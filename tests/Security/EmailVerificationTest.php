<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\EmailVerification;
use App\Security\Exception\InvalidEmailVerificationException;
use App\Tests\Integration\Web\WebApiTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class EmailVerificationTest extends WebApiTestCase
{
    private function service(): EmailVerification
    {
        $service = self::getContainer()->get(EmailVerification::class);
        self::assertInstanceOf(EmailVerification::class, $service);

        return $service;
    }

    public function testAnIssuedLinkConfirmsTheAddressOnceAndOnly(): void
    {
        $user = $this->seedUser('bob');

        $token = $this->service()->issue($user);

        self::assertTrue($user->isAwaitingEmailVerification());
        self::assertSame($user->getId()->toRfc4122(), $this->service()->confirm($token)->getId()->toRfc4122());
        self::assertFalse($user->isAwaitingEmailVerification());
        $this->expectException(InvalidEmailVerificationException::class);
        $this->service()->confirm($token);
    }

    public function testTheTokenIsNeverStored(): void
    {
        $user = $this->seedUser('bob');

        $token = $this->service()->issue($user);

        $stored = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        self::assertInstanceOf(\Doctrine\ORM\EntityManagerInterface::class, $stored);
        $hash = $stored->getConnection()->fetchOne('SELECT email_verification_hash FROM app_user WHERE username = ?', ['bob']);
        self::assertIsString($hash);
        self::assertStringNotContainsString(substr($token, -43), $hash);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'garbage' => ['not a token'];
        yield 'unknown account' => ['ver_'.str_repeat('0', 32).'_'.str_repeat('A', 43)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTokens')]
    public function testAnythingElseIsRejectedTheSameWay(string $token): void
    {
        $this->expectException(InvalidEmailVerificationException::class);
        $this->service()->confirm($token);
    }

    public function testAWrongSecretForARealAccountIsRejected(): void
    {
        $user = $this->seedUser('bob');
        $this->service()->issue($user);
        $forged = 'ver_'.str_replace('-', '', $user->getId()->toRfc4122()).'_'.str_repeat('A', 43);

        $this->expectException(InvalidEmailVerificationException::class);
        $this->service()->confirm($forged);
    }
}
