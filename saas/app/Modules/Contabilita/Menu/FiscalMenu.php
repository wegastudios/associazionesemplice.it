<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Menu;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;

/** Le voci di menu degli add-on Fiscale e Contabilità avanzata, nel gruppo «Cassa e conti». */
final readonly class FiscalMenu implements MenuSection
{
    public function links(): array
    {
        return [
            new MenuLink('Cassa e conti', '/gestionale/rendiconto-provvisorio', 'Rendiconto provvisorio', 'FileText', Ability::ViewFunds, Feature::ProvisionalStatement),
            new MenuLink('Cassa e conti', '/gestionale/registri-iva', 'Registri IVA', 'BookOpen', Ability::ViewFunds, Feature::VatRegisters),
            new MenuLink('Cassa e conti', '/gestionale/legge-398', 'Regime L.398', 'Trophy', Ability::ViewFunds, Feature::L398),
            new MenuLink('Cassa e conti', '/gestionale/trasparenza', 'Trasparenza contributi', 'Landmark', Ability::ViewFunds, Feature::Transparency),
            new MenuLink('Cassa e conti', '/gestionale/cinque-per-mille', '5 per mille', 'Receipt', Ability::ViewFunds, Feature::FivePerMille),
            new MenuLink('Cassa e conti', '/gestionale/partita-doppia', 'Partita doppia', 'Landmark', Ability::ViewFunds, Feature::DoubleEntry),
            new MenuLink('Cassa e conti', '/gestionale/relazione-di-missione', 'Relazione di missione', 'FileText', Ability::ViewFunds, Feature::MissionReport),
            new MenuLink('Cassa e conti', '/gestionale/regole-fiscali', 'Regole fiscali', 'ListChecks', Ability::ViewAccounting, Feature::FiscalRules),
        ];
    }
}
