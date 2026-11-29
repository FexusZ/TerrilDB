<?php

declare(strict_types=1);

namespace App\Http\Web;

use App\Audit\AuditAction;
use App\Audit\AuditLog;
use App\Audit\AuditOutcome;
use App\Http\Json\JsonInput;
use App\Http\Json\TooManyAttemptsException;
use App\Http\Web\Security\LockoutOutcome;
use App\Http\Web\Security\LoginThrottle;
use App\Invitation\InvitationService;
use App\Repository\UserRepository;
use App\Security\AccountRequestIntake;
use App\Security\Exception\AccountPendingException;
use App\Security\Exception\InvalidSecondFactorException;
use App\Security\Exception\LoginFailedException;
use App\Security\Exception\RegistrationBlockedException;
use App\Security\Exception\SecondFactorRequiredException;
use App\Security\LoginService;
use App\Security\UserRegistrar;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

final readonly class AccountController
{
    public function __construct(
        private RegistrationPolicy $registration,
        private UserRegistrar $registrar,
        private AccountRequestIntake $intake,
        private InvitationService $invitations,
        private LoginService $login,
        private LoginThrottle $throttle,
        private WebSession $session,
        private AuditLog $audit,
        private UserRepository $users,
        private RateLimiterFactoryInterface $loginNoticeLimiter,
        private RateLimiterFactoryInterface $registrationRequestLimiter,
    ) {
    }

    #[Route('/web/register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $input = JsonInput::fromRequest($request);
        $email = $input->string('email');
        $username = $input->string('username');
        $password = $input->string('password');

        $invitation = $input->optionalString('invitation');

        if (null !== $invitation) {
            $user = $this->invitations->register($invitation, $email, $username, $password);
        } elseif ($this->registration->isOpen()) {
            $user = $this->registrar->register($email, $username, $password);
        } elseif ($this->registration->needsApproval()) {
            return $this->requestAccount($request, $email, $username, $password);
        } else {
            return new JsonResponse(['error' => 'registration_closed'], Response::HTTP_FORBIDDEN);
        }
        $this->audit->record($this->session->auditContext($user), AuditAction::AccountRegistered, subject: $user->getId(), details: ['invited' => null !== $invitation]);

        return new JsonResponse(['user' => UserPresenter::present($user)], Response::HTTP_CREATED);
    }

    private function requestAccount(Request $request, string $email, string $username, #[\SensitiveParameter] string $password): JsonResponse
    {
        // Avant le plafond horaire : une adresse bloquée doit l'apprendre même après avoir épuisé ses essais.
        try {
            $this->intake->assertNotBlocked($request->getClientIp());
        } catch (RegistrationBlockedException $blocked) {
            // Une mention par minute et par adresse : un acharnement ne doit pas remplir le journal.
            if ($this->loginNoticeLimiter->create('registration-blocked:'.$this->intake->origin($request->getClientIp()))->consume()->isAccepted()) {
                $this->audit->record($this->session->auditContext(null), AuditAction::AccountBlocked, AuditOutcome::Refused);
            }

            throw $blocked;
        }
        $limit = $this->registrationRequestLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyAttemptsException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }

        ['user' => $user, 'retry' => $retry, 'ignored' => $ignored] = $this->intake->submit($email, $username, $password, $request->getClientIp());
        // Une redemande ignorée n'alerte personne ; une seule mention par minute et par compte dans le journal.
        if (!$ignored || $this->loginNoticeLimiter->create('retry-ignored:'.$user->getId()->toRfc4122())->consume()->isAccepted()) {
            $this->audit->record($this->session->auditContext($user), $ignored ? AuditAction::AccountRetryIgnored : ($retry ? AuditAction::AccountRetried : AuditAction::AccountRequested), $ignored ? AuditOutcome::Refused : AuditOutcome::Success, subject: $user->getId());
        }

        return new JsonResponse(['status' => 'pending'], Response::HTTP_ACCEPTED);
    }

    #[Route('/web/login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $input = JsonInput::fromRequest($request);
        $login = $input->string('login');
        $password = $input->string('password');
        $code = $input->optionalString('code');

        try {
            $this->throttle->hitLogin($request->getClientIp(), $login);
        } catch (TooManyAttemptsException $blocked) {
            // Une seule mention par minute : un attaquant qui insiste ne doit pas remplir le journal.
            if ($this->loginNoticeLimiter->create(hash('sha256', mb_strtolower(trim($login))))->consume()->isAccepted()) {
                $this->audit->record($this->session->auditContext($this->users->findByLogin($login)), AuditAction::LoginThrottled, AuditOutcome::Refused);
            }

            throw $blocked;
        }

        try {
            $result = $this->login->authenticate($login, $password, $code);
        } catch (LoginFailedException $failure) {
            // Demander le code n'est pas un échec : c'est l'étape suivante de la connexion.
            if (!$failure instanceof SecondFactorRequiredException) {
                $reason = match (true) {
                    $failure instanceof InvalidSecondFactorException => 'invalid_second_factor',
                    $failure instanceof AccountPendingException => 'account_pending',
                    default => 'invalid_credentials',
                };
                $this->audit->record($this->session->auditContext($this->users->findByLogin($login)), AuditAction::LoginFailure, AuditOutcome::Failed, details: ['reason' => $reason]);
                $this->recordLockout($this->throttle->failed($request->getClientIp(), $login), $login);
            }

            throw $failure;
        }
        $this->throttle->succeeded($login, $request->getClientIp());

        $this->session->open($result->user, $result->key);
        $context = $this->session->auditContext($result->user);
        $this->audit->record($context, AuditAction::LoginSuccess);
        if ($result->usedRecoveryCode) {
            $this->audit->record($context, AuditAction::RecoveryUsed);
        }

        return new JsonResponse(['user' => UserPresenter::present($result->user), 'recoveryCodeUsed' => $result->usedRecoveryCode]);
    }

    #[Route('/web/me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        return new JsonResponse(['user' => UserPresenter::present($this->session->user())]);
    }

    /**
     * Un blocage ou un bannissement qui vient d'être décidé : une ligne au journal (genre et durée, jamais le compte saisi).
     */
    private function recordLockout(?LockoutOutcome $outcome, string $login): void
    {
        if (null === $outcome) {
            return;
        }
        $this->audit->record(
            $this->session->auditContext($this->users->findByLogin($login)),
            AuditAction::LoginThrottled,
            AuditOutcome::Refused,
            details: ['kind' => $outcome->kind->value, 'seconds' => $outcome->seconds],
        );
    }
}
