<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu dell'add-on Comunicazioni. */
final readonly class ComunicazioniMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Comunicazioni', '/gestionale/comunicazioni', 'Email ai soci', 'Mail', Ability::ViewActivities, Feature::Communications),
            new MenuLink('Comunicazioni', '/gestionale/comunicazioni/sms', 'SMS ai soci', 'Megaphone', Ability::ViewActivities, Feature::Communications),
            new MenuLink('Comunicazioni', '/gestionale/comunicazioni/newsletter', 'Newsletter', 'Megaphone', Ability::ViewActivities, Feature::Communications),
        ];
    }
}
