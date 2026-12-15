<?php

declare(strict_types=1);

namespace App\Modules\Core\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** La voce di menu dei testi personalizzati: solo a funzione accesa, per chi cambia le impostazioni. */
final readonly class TextsMenu implements MenuSection
{
    public function links(): array
    {
        return [new MenuLink('Gestione', '/gestionale/testi', 'Testi personalizzati', 'FileText', Ability::ManageSettings, Feature::CustomTexts)];
    }
}
