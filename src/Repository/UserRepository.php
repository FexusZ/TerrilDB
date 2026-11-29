<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Role;
use App\Entity\AccountStatus;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<User>
 */
final class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function save(User $user): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->persist($user);
        $entityManager->flush();
    }

    /** UPDATE direct : ni la version ni l'entité ne bougent, une connexion simultanée ne se heurte à rien. */
    public function recordLogin(User $user, \DateTimeImmutable $at): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE app_user SET last_login_at = :at WHERE id = :id',
            ['at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'id' => $user->getId()->toRfc4122()],
        );
    }

    public function remove(User $user): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->remove($user);
        $entityManager->flush();
    }

    /**
     * Les demandes de compte qui attendent un administrateur, de la plus ancienne à la plus récente.
     *
     * @return list<User>
     */
    public function findPending(): array
    {
        return $this->findBy(['status' => AccountStatus::Pending], ['createdAt' => 'ASC']);
    }

    /**
     * Ce qu'un administrateur doit traiter : les demandes en attente, puis les comptes refusés (à relire, supprimer ou accepter).
     *
     * @return list<User>
     */
    public function findRequests(): array
    {
        return $this->findBy(['status' => [AccountStatus::Pending, AccountStatus::Rejected]], ['createdAt' => 'ASC']);
    }

    public function countPending(): int
    {
        // Une demande dont l'adresse attend encore sa confirmation ne sonne pas la cloche.
        return $this->count(['status' => AccountStatus::Pending, 'emailVerificationHash' => null]);
    }

    public function countUnseenReattempts(): int
    {
        return $this->count(['status' => AccountStatus::Rejected, 'reattemptUnseen' => true]);
    }

    public function countRejectedFrom(string $origin): int
    {
        return $this->count(['status' => AccountStatus::Rejected, 'requestOrigin' => $origin]);
    }

    /**
     * Un compte refusé qui porte cet e-mail ou ce nom d'utilisateur.
     */
    public function findRejectedByIdentity(string $email, string $username): ?User
    {
        return $this->findOneBy(['status' => AccountStatus::Rejected, 'email' => mb_strtolower(trim($email))])
            ?? $this->findOneBy(['status' => AccountStatus::Rejected, 'username' => strtolower(trim($username))]);
    }

    /**
     * @return list<string> les e-mails des administrateurs
     */
    public function administratorEmails(): array
    {
        return array_map(static fn (User $user): string => $user->getEmail(), $this->findBy(['role' => \App\Entity\Role::Admin, 'status' => AccountStatus::Active]));
    }

    /**
     * Connexion par e-mail ou nom d'utilisateur. Un identifiant contenant « @ » est toujours un e-mail :
     * les noms d'utilisateur n'en contiennent pas, il n'y a donc aucune ambiguïté.
     */
    public function findByLogin(string $login): ?User
    {
        $login = mb_strtolower(trim($login));
        if ('' === $login) {
            return null;
        }

        return $this->findOneBy(str_contains($login, '@') ? ['email' => $login] : ['username' => $login]);
    }

    /**
     * Tous les comptes, du plus ancien au plus récent (l'identifiant UUID v7 départage).
     *
     * @return list<User>
     */
    public function findAllByAge(): array
    {
        return $this->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Verrouille (jusqu'à la fin de la transaction en cours) les administrateurs actifs, toujours dans le même
     * ordre : deux transactions s'attendent au lieu de décider chacune sur un décompte périmé.
     */
    public function lockActiveAdmins(): void
    {
        $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT id FROM app_user WHERE role = :role AND disabled_at IS NULL ORDER BY id FOR UPDATE',
            ['role' => Role::Admin->value],
        )->fetchAllAssociative();
    }

    public function countActiveAdmins(): int
    {
        return $this->count(['role' => Role::Admin, 'disabledAt' => null]);
    }
}
