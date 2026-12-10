<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu dell'add-on Fattura elettronica. */
final readonly class FatturazioneMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Fatture', '/gestionale/fatture', 'Fatture elettroniche', 'Receipt', Ability::ViewAccounting, Feature::EInvoice),
            new MenuLink('Fatture', '/gestionale/fatture-ricevute', 'Fatture ricevute', 'Receipt', Ability::ViewAccounting, Feature::EInvoice),
            new MenuLink('Fatture', '/gestionale/fatture-archivio', 'Archivio documenti', 'Receipt', Ability::ViewAccounting, Feature::EInvoiceArchive),
        ];
    }
}
