<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu dell'add-on Vita associativa. */
final readonly class VitaAssociativaMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/assemblee', 'Assemblee', 'Users', Ability::ViewPeople, Feature::AssociationLife),
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/votazioni', 'Votazioni e sondaggi', 'Vote', Ability::ViewPeople, Feature::AssociationLife),
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/inventario', 'Inventario e prestiti', 'ClipboardList', Ability::ViewActivities, Feature::AssociationLife),
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/convenzioni', 'Convenzioni', 'Receipt', Ability::ViewActivities, Feature::AssociationLife),
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/documenti', 'Documenti', 'Inbox', Ability::ViewPeople, Feature::AssociationLife),
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/verbali', 'Libro dei verbali', 'FileText', Ability::ViewPeople, Feature::AssociationLife),
            new MenuLink('Vita associativa', '/gestionale/vita-associativa/direttivo', 'Consiglio direttivo', 'Users', Ability::ViewPeople, Feature::AssociationLife),
        ];
    }
}
