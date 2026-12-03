<?php

declare(strict_types=1);

namespace App\Modules\Ai\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** La voce di menu dell'AI con la propria chiave, in «Gestione»: vale per tutte le funzioni AI. */
final readonly class AiMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Gestione', '/gestionale/ai', 'AI con la tua chiave', 'ListChecks', Ability::ManageSettings, Feature::AiByok),
        ];
    }
}
