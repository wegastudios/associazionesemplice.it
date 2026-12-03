<?php

declare(strict_types=1);

namespace App\Modules\Sito\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu dell'add-on Sito. */
final readonly class SitoMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Sito', '/gestionale/sito', 'Siti web', 'Globe', Ability::ManageSettings, Feature::Site),
            new MenuLink('Sito', '/gestionale/sito/ai', 'AI con la tua chiave', 'Globe', Ability::ManageSettings, Feature::SiteByok),
        ];
    }
}
