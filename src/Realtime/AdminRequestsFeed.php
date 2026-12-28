<?php

declare(strict_types=1);

namespace App\Realtime;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Prévient en temps réel les administrateurs connectés que les demandes de compte ont changé (nouvelle demande, redemande,
 * décision d'un autre administrateur). Le message est PRIVÉ (seul un cookie d'abonnement d'administrateur le reçoit) et ne dit
 * rien : le navigateur relit le compteur, il n'apprend ni qui a demandé ni pourquoi. C'est un confort : un hub absent ou en
 * panne ne fait jamais échouer l'action en cours, l'interface relit alors le compteur à intervalle régulier.
 */
final readonly class AdminRequestsFeed
{
    public const TOPIC = '/terrildb/admin/account-requests';

    public function __construct(
        private HubInterface $hub,
        private LoggerInterface $logger,
        private bool $enabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function changed(): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            $this->hub->publish(new Update(self::TOPIC, '{"type":"changed"}', private: true));
        } catch (\Throwable $failure) {
            $this->logger->error('Realtime notification not published.', ['exception' => $failure]);
        }
    }
}
