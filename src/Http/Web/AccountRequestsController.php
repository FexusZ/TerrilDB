<?php

declare(strict_types=1);

namespace App\Http\Web;

use App\Audit\AuditAction;
use App\Audit\AuditLog;
use App\Entity\User;
use App\Security\AccountRequestService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Les demandes de compte en attente (administrateurs seulement).
 */
final readonly class AccountRequestsController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(
        private AccountRequestService $requests,
        private WebSession $session,
        private AuditLog $audit,
    ) {
    }

    #[Route('/web/account-requests', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['requests' => array_map(
            static fn (User $user): array => [
                'id' => $user->getId()->toRfc4122(),
                'username' => $user->getUsername(),
                'email' => $user->getEmail(),
                'createdAt' => $user->getCreatedAt()->format(\DATE_ATOM),
            ],
            $this->requests->pending($this->session->user()),
        )]);
    }

    #[Route('/web/account-requests/{id}/approve', requirements: self::ID, methods: ['POST'])]
    public function approve(string $id): Response
    {
        $admin = $this->session->user();
        $user = $this->requests->approve($admin, Uuid::fromString($id));
        $this->audit->record($this->session->auditContext($admin), AuditAction::AccountApproved, subject: $user->getId());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/web/account-requests/{id}/reject', requirements: self::ID, methods: ['POST'])]
    public function reject(string $id): Response
    {
        $admin = $this->session->user();
        $uuid = Uuid::fromString($id);
        $this->requests->reject($admin, $uuid);
        $this->audit->record($this->session->auditContext($admin), AuditAction::AccountRejected, subject: $uuid);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
