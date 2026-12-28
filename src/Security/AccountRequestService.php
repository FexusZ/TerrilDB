<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Invitation\Exception\NotAnAdministratorException;
use App\Realtime\AdminRequestsFeed;
use App\Repository\UserRepository;
use App\Security\Exception\AccountRequestNotFoundException;
use Symfony\Component\Uid\Uuid;

/**
 * Les demandes de compte faites sans invitation : un administrateur les liste, puis les accepte (le compte devient un
 * membre ordinaire), les refuse (le compte est gardé « refusé », avec une note de contexte, pour reconnaître une
 * redemande) ou les supprime (ses identifiants redeviennent libres : utile après une erreur de saisie). Rien n'a pu être
 * chiffré pour un compte non accepté : il n'a jamais ouvert de session, donc aucune connexion ni aucun jeton.
 */
final readonly class AccountRequestService
{
    public function __construct(
        private UserRepository $users,
        private EmailVerification $verification,
        private AccountRequestMailer $mailer,
        private AdminRequestsFeed $feed,
    ) {
    }

    /**
     * Le lien reçu par le demandeur : sa demande rejoint la cloche et les administrateurs en sont prévenus.
     *
     * @throws Exception\InvalidEmailVerificationException
     */
    public function confirmEmail(#[\SensitiveParameter] string $token): User
    {
        $user = $this->verification->confirm($token);
        $this->feed->changed();
        if ($user->isPending()) {
            $this->mailer->newRequest($this->users->administratorEmails(), $user->getUsername());
        }

        return $user;
    }

    /**
     * @return list<User>
     */
    public function requests(User $admin): array
    {
        $this->assertAdmin($admin);

        return $this->users->findRequests();
    }

    /**
     * Ce que la cloche affiche : les nouvelles demandes, et les redemandes de comptes refusés pas encore écartées.
     *
     * @return array{pending: int, reattempts: int, total: int}
     */
    public function counts(User $admin): array
    {
        $this->assertAdmin($admin);
        $pending = $this->users->countPending();
        $reattempts = $this->users->countUnseenReattempts();

        return ['pending' => $pending, 'reattempts' => $reattempts, 'total' => $pending + $reattempts];
    }

    public function approve(User $admin, Uuid $id): User
    {
        $user = $this->find($admin, $id);
        $user->approve();
        $this->users->save($user);
        $this->feed->changed();

        return $user;
    }

    public function reject(User $admin, Uuid $id, ?string $note): User
    {
        $user = $this->find($admin, $id);
        $user->reject($note);
        $this->users->save($user);
        $this->feed->changed();

        return $user;
    }

    public function delete(User $admin, Uuid $id): User
    {
        $user = $this->find($admin, $id);
        $this->users->remove($user);
        $this->feed->changed();

        return $user;
    }

    public function dismiss(User $admin, Uuid $id): User
    {
        $user = $this->find($admin, $id);
        $user->dismissReattempts();
        $this->users->save($user);
        $this->feed->changed();

        return $user;
    }

    private function find(User $admin, Uuid $id): User
    {
        $this->assertAdmin($admin);
        $user = $this->users->find($id);

        return null !== $user && ($user->isPending() || $user->isRejected()) ? $user : throw AccountRequestNotFoundException::create();
    }

    private function assertAdmin(User $user): void
    {
        if (!$user->isAdmin()) {
            throw NotAnAdministratorException::create();
        }
    }
}
