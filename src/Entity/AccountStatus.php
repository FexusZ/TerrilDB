<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Un compte « en attente » a été demandé sans lien d'invitation : il n'ouvre aucune session tant qu'un
 * administrateur ne l'a pas accepté.
 */
enum AccountStatus: string
{
    case Active = 'active';
    case Pending = 'pending';
}
