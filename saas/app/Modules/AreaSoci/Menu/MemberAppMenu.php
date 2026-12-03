<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** La voce di menu dell'add-on «App dei soci». */
final readonly class MemberAppMenu implements MenuSection
{
    public function links(): array
    {
        return [new MenuLink('Gestione', '/gestionale/area-soci/app', 'App dei soci', 'Users', Ability::ManageSettings, Feature::MemberApp)];
    }
}
