<?php

declare(strict_types=1);

namespace App\Http\Web;

use App\Repository\UserRepository;

/**
 * Qui peut créer un compte sans invitation : `first_only` (défaut) n'accepte que le premier compte
 * d'une installation vide, `open` accepte tout le monde, `approval` accepte les demandes mais un administrateur doit les valider. Deux premières inscriptions simultanées peuvent passer
 * toutes les deux : acceptable pour une installation que son propriétaire configure lui-même.
 */
final readonly class RegistrationPolicy
{
    public function __construct(
        private string $mode,
        private UserRepository $users,
    ) {
    }

    public function isOpen(): bool
    {
        return 'open' === $this->mode || 0 === $this->users->count([]);
    }

    /**
     * `approval` : tout le monde peut demander un compte sans invitation, mais il reste en attente de la décision d'un
     * administrateur. Le premier compte d'une installation vide n'attend personne (il n'y a encore aucun administrateur).
     */
    public function needsApproval(): bool
    {
        return 'approval' === $this->mode && $this->users->count([]) > 0;
    }
}
