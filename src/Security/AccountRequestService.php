<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Invitation\Exception\NotAnAdministratorException;
use App\Repository\UserRepository;
use App\Security\Exception\AccountRequestNotFoundException;
use Symfony\Component\Uid\Uuid;

/**
 * Les demandes de compte faites sans invitation : un administrateur les liste, puis les accepte (le compte devient un
 * membre ordinaire) ou les refuse (le compte est supprimé, ses identifiants redeviennent libres). Rien n'a pu être
 * chiffré pour un compte en attente : il n'a jamais ouvert de session, donc aucune connexion ni aucun jeton.
 */
final readonly class AccountRequestService
{
    public function __construct(private UserRepository $users)
    {
    }

    /**
     * @return list<User>
     */
    public function pending(User $admin): array
    {
        $this->assertAdmin($admin);

        return $this->users->findPending();
    }

    public function approve(User $admin, Uuid $id): User
    {
        $user = $this->find($admin, $id);
        $user->approve();
        $this->users->save($user);

        return $user;
    }

    public function reject(User $admin, Uuid $id): User
    {
        $user = $this->find($admin, $id);
        $this->users->remove($user);

        return $user;
    }

    private function find(User $admin, Uuid $id): User
    {
        $this->assertAdmin($admin);
        $user = $this->users->find($id);

        return null !== $user && $user->isPending() ? $user : throw AccountRequestNotFoundException::create();
    }

    private function assertAdmin(User $user): void
    {
        if (!$user->isAdmin()) {
            throw NotAnAdministratorException::create();
        }
    }
}
