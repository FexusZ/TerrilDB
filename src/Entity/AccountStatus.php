<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Un compte « en attente » a été demandé sans lien d'invitation : il n'ouvre aucune session tant qu'un
 * administrateur ne l'a pas accepté ; refusé, il est gardé (avec la note de l'administrateur) pour reconnaître une redemande.
 */
enum AccountStatus: string
{
    case Active = 'active';
    case Pending = 'pending';
    case Rejected = 'rejected';
}
