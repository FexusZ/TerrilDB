<?php

declare(strict_types=1);

namespace App\Http\Web;

use App\Invitation\Exception\NotAnAdministratorException;
use App\Realtime\AdminRequestsFeed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Autorise le navigateur d'un administrateur à écouter le flux des demandes de compte : un cookie signé (HttpOnly, SameSite
 * strict, limité au chemin du hub) qui n'autorise QUE l'écoute de ce sujet. Un membre n'en reçoit jamais.
 */
final readonly class RealtimeController
{
    public function __construct(
        private AdminRequestsFeed $feed,
        private Authorization $authorization,
        private WebSession $session,
    ) {
    }

    #[Route('/web/realtime', methods: ['GET'])]
    public function realtime(Request $request): JsonResponse
    {
        if (!$this->session->user()->isAdmin()) {
            throw NotAnAdministratorException::create();
        }
        if (!$this->feed->isEnabled()) {
            return new JsonResponse(['enabled' => false]);
        }

        $this->authorization->setCookie($request, [AdminRequestsFeed::TOPIC]);

        return new JsonResponse(['enabled' => true, 'url' => '/.well-known/mercure', 'topic' => AdminRequestsFeed::TOPIC]);
    }
}
