<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu della Tesoreria arrivate con gli add-on (preventivo e report di gestione), nel gruppo «Cassa e conti». */
final readonly class TreasuryMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Cassa e conti', '/gestionale/preventivo', 'Bilancio preventivo', 'ClipboardList', Ability::ViewAccounting, Feature::Budget),
            new MenuLink('Cassa e conti', '/gestionale/report-di-gestione', 'Report di gestione', 'Landmark', Ability::ViewAccounting, Feature::Budget),
        ];
    }
}
