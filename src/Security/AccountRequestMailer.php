<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Prévient les administrateurs par e-mail d'une demande de compte, quand l'installation sait envoyer (expéditeur et adresse
 * publique, comme pour les invitations). Les destinataires sont en copie cachée : ils ne se voient pas entre eux. Un envoi qui
 * échoue ne fait jamais échouer la demande : la cloche de l'interface reste la source fiable.
 */
final readonly class AccountRequestMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private string $from,
        private string $publicUrl,
    ) {
    }

    /**
     * @param list<string> $administrators
     */
    public function newRequest(array $administrators, string $username): void
    {
        $this->send($administrators, 'Nouvelle demande de compte sur TerrilDB', \sprintf("« %s » demande un compte sans invitation.\n\nAcceptez ou refusez la demande ici :\n%s\n", $username, $this->listUrl()));
    }

    /**
     * @param list<string> $administrators
     */
    public function retryAfterRefusal(array $administrators, string $username): void
    {
        $this->send($administrators, 'Nouvelle tentative après un refus sur TerrilDB', \sprintf("« %s », dont la demande avait été refusée, a redemandé un compte. Aucun nouveau compte n'a été créé.\n\nVoir la demande, la note laissée au refus, ou la supprimer :\n%s\n", $username, $this->listUrl()));
    }

    private function listUrl(): string
    {
        return rtrim($this->publicUrl, '/').'/app/security/requests';
    }

    /**
     * @param list<string> $administrators
     */
    private function send(array $administrators, string $subject, string $text): void
    {
        if ('' === $this->from || '' === $this->publicUrl) {
            return;
        }
        $recipients = [];
        foreach ($administrators as $address) {
            try {
                $recipients[] = new Address(trim($address));
            } catch (\InvalidArgumentException) {
                // Une adresse illisible ne doit pas priver les autres administrateurs du message.
            }
        }
        if ([] === $recipients) {
            return;
        }

        try {
            $this->mailer->send((new Email())->from($this->from)->bcc(...$recipients)->subject($subject)->text($text));
        } catch (TransportExceptionInterface) {
            // Voir la description de la classe.
        }
    }
}
