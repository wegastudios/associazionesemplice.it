<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** La voce «Copia nel cloud» in «Gestione», per titolare e amministratore. */
final readonly class CloudCopyMenu implements MenuSection
{
    public function links(): array
    {
        return [new MenuLink('Gestione', '/gestionale/copia-nel-cloud', 'Copia nel cloud', 'FileText', Ability::ManageSettings, Feature::CloudCopy)];
    }
}
