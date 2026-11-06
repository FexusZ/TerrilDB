<?php

declare(strict_types=1);

namespace App\Http\Web;

use App\Audit\AuditAction;
use App\Audit\AuditLog;
use App\Entity\User;
use App\Http\Json\JsonInput;
use App\Security\AccountRequestService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
                'status' => $user->getStatus()->value,
                'emailVerified' => !$user->isAwaitingEmailVerification(),
                'note' => $user->getDecisionNote(),
                'reattempts' => $user->getReattempts(),
                'reattemptUnseen' => $user->hasUnseenReattempt(),
                'reattemptsCapped' => $user->hasReachedReattemptLimit(),
            ],
            $this->requests->requests($this->session->user()),
        )]);
    }

    #[Route('/web/verify-email', methods: ['POST'])]
    public function verifyEmail(Request $request): JsonResponse
    {
        $user = $this->requests->confirmEmail(JsonInput::fromRequest($request)->string('token'));
        $this->audit->record($this->session->auditContext($user), AuditAction::AccountEmailVerified, subject: $user->getId());

        return new JsonResponse(['status' => 'verified']);
    }

    #[Route('/web/account-requests/count', methods: ['GET'])]
    public function count(): JsonResponse
    {
        return new JsonResponse($this->requests->counts($this->session->user()));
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
    public function reject(string $id, Request $request): Response
    {
        $admin = $this->session->user();
        $note = '' === $request->getContent() ? null : JsonInput::fromRequest($request)->optionalString('note');
        $user = $this->requests->reject($admin, Uuid::fromString($id), $note);
        $this->audit->record($this->session->auditContext($admin), AuditAction::AccountRejected, subject: $user->getId());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/web/account-requests/{id}/dismiss', requirements: self::ID, methods: ['POST'])]
    public function dismiss(string $id): Response
    {
        $this->requests->dismiss($this->session->user(), Uuid::fromString($id));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/web/account-requests/{id}', requirements: self::ID, methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        $admin = $this->session->user();
        $user = $this->requests->delete($admin, Uuid::fromString($id));
        $this->audit->record($this->session->auditContext($admin), AuditAction::AccountDeleted, subject: $user->getId());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
