<?php

declare(strict_types=1);

namespace App\Modules\Ai\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu dell'AI: le domande sui dati in «Cassa e conti», la chiave in «Gestione». */
final readonly class AiMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Cassa e conti', '/gestionale/domande-sui-dati', 'Domande sui dati', 'ListChecks', null, Feature::AiQuestions),
            new MenuLink('Gestione', '/gestionale/ai', 'AI con la tua chiave', 'ListChecks', Ability::ManageSettings, Feature::AiByok),
        ];
    }
}
