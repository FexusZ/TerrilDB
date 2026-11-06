<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\AccountRequestMailer;
use App\Tests\Invitation\RecordingMailer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

final class AccountRequestMailerTest extends TestCase
{
    private function mailer(RecordingMailer $transport, string $from = 'terrildb@example.test', string $url = 'https://db.example.test/'): AccountRequestMailer
    {
        return new AccountRequestMailer($transport, $from, $url);
    }

    private function sentTo(RecordingMailer $transport): Email
    {
        self::assertCount(1, $transport->sent);
        $mail = $transport->sent[0];
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }

    public function testAdministratorsAreToldOfANewRequestWithALinkToTheList(): void
    {
        $transport = new RecordingMailer();

        $this->mailer($transport)->newRequest(['a@example.test', 'b@example.test'], 'bob');

        $mail = $this->sentTo($transport);
        self::assertSame(['a@example.test', 'b@example.test'], array_map(static fn ($a): string => $a->getAddress(), $mail->getBcc()));
        self::assertSame([], $mail->getTo());
        self::assertStringContainsString('Nouvelle demande de compte', (string) $mail->getSubject());
        self::assertStringContainsString('bob', (string) $mail->getTextBody());
        self::assertStringContainsString('https://db.example.test/app/security/requests', (string) $mail->getTextBody());
    }

    public function testARetryAfterARefusalHasItsOwnSubject(): void
    {
        $transport = new RecordingMailer();

        $this->mailer($transport)->retryAfterRefusal(['a@example.test'], 'bob');

        $mail = $this->sentTo($transport);
        self::assertStringContainsString('refus', (string) $mail->getSubject());
        self::assertStringNotContainsString('Nouvelle demande', (string) $mail->getSubject());
    }

    public function testNothingIsSentWithoutSenderPublicAddressOrRecipient(): void
    {
        $transport = new RecordingMailer();

        $this->mailer($transport, from: '')->newRequest(['a@example.test'], 'bob');
        $this->mailer($transport, url: '')->newRequest(['a@example.test'], 'bob');
        $this->mailer($transport)->newRequest([], 'bob');

        self::assertSame([], $transport->sent);
    }

    public function testAFailingTransportNeverBreaksTheRequest(): void
    {
        $transport = new RecordingMailer(new TransportException('smtp down'));

        $this->mailer($transport)->newRequest(['a@example.test'], 'bob');

        self::assertSame([], $transport->sent);
    }

    public function testAnInvalidAdministratorAddressIsSkippedNotFatal(): void
    {
        $transport = new RecordingMailer();

        $this->mailer($transport)->newRequest(['not an address', 'ok@example.test'], 'bob');

        self::assertSame(['ok@example.test'], array_map(static fn ($a): string => $a->getAddress(), $this->sentTo($transport)->getBcc()));
    }

    public function testTheRequesterReceivesAVerificationLinkBuiltFromThePublicAddress(): void
    {
        $transport = new RecordingMailer();
        $mailer = $this->mailer($transport);

        $mailer->verification('bob@example.test', 'bob', 'ver_abc');

        $mail = $this->sentTo($transport);
        self::assertSame(['bob@example.test'], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
        self::assertStringContainsString('https://db.example.test/app/verify-email?token=ver_abc', (string) $mail->getTextBody());
        self::assertTrue($mailer->isEnabled());
        self::assertFalse($this->mailer(new RecordingMailer(), from: '')->isEnabled());
    }
}
