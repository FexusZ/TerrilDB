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

    public function isEnabled(): bool
    {
        return '' !== $this->from && '' !== $this->publicUrl;
    }

    /**
     * Au demandeur : confirmer que l'adresse saisie est bien la sienne. Un échec d'envoi n'annule pas la demande.
     */
    public function verification(string $to, string $username, #[\SensitiveParameter] string $token): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $this->mailer->send((new Email())->from($this->from)->to(new Address(trim($to)))->subject('Confirmez votre adresse e-mail pour TerrilDB')->text(\sprintf(
                "Bonjour %s,\n\nVotre demande de compte a bien été reçue. Confirmez que cette adresse est la vôtre :\n%s\n\nLe lien ne sert qu'une fois et expire dans 24 heures. Un administrateur étudiera ensuite votre demande.\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n",
                $username,
                rtrim($this->publicUrl, '/').'/app/verify-email?token='.$token,
            )));
        } catch (TransportExceptionInterface|\InvalidArgumentException) {
            // La demande reste enregistrée : l'administrateur peut la traiter sans la confirmation.
        }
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
