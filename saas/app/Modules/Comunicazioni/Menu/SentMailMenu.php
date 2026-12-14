<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** «Posta inviata» c'è per tutti: le email partono anche senza l'add-on Comunicazioni. */
final readonly class SentMailMenu implements MenuSection
{
    public function links(): array
    {
        return [new MenuLink('Gestione', '/gestionale/posta-inviata', 'Posta inviata', 'Mail', Ability::ManageSettings)];
    }
}
