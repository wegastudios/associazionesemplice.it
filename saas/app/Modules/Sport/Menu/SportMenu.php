<?php

declare(strict_types=1);

namespace App\Modules\Sport\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu dell'add-on Sport. */
final readonly class SportMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Sport', '/gestionale/sport/affiliazioni', 'Affiliazioni', 'Trophy', Ability::ViewPeople, Feature::Sport),
            new MenuLink('Sport', '/gestionale/sport/tessere', 'Tessere degli enti', 'Trophy', Ability::ViewPeople, Feature::Sport),
            new MenuLink('Sport', '/gestionale/sport/assicurazioni', 'Assicurazioni dei volontari', 'Trophy', Ability::ViewPeople, Feature::Sport),
            new MenuLink('Sport', '/gestionale/sport/lavoro', 'Lavoro sportivo', 'Trophy', Ability::IssueRefunds, Feature::Sport),
            new MenuLink('Sport', '/gestionale/sport/rimborsi', 'Rimborsi ai volontari', 'Trophy', Ability::IssueRefunds, Feature::Sport),
            new MenuLink('Sport', '/gestionale/sport/discipline', 'Sport e discipline', 'Trophy', Ability::ViewPeople, Feature::Sport),
        ];
    }
}
