<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Rules\FivePerMilleRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Bacheca: rendiconti del 5 per mille scaduti o in scadenza, trasmissioni e pubblicazioni da fare (dal plugin, FivePerMille::alerts). */
final readonly class FivePerMilleHome implements HomeWidget
{
    public function __construct(private FivePerMilleService $fpm) {}

    public function items(Operator $operator): array
    {
        if (! $this->fpm->enabled() || ! $this->fpm->remindersOn() || ! $operator->can(Ability::ViewAccounting)) {
            return [];
        }
        $out = [];
        foreach ($this->fpm->alerts() as $a) {
            $due = date('d/m/Y', (int) strtotime($a['due']));
            $title = match ($a['todo']) {
                // Titolare 9/12/2026: nell'avviso il dove, la piattaforma del Ministero.
                'trasmissione' => '5 per mille '.$a['tax_year'].': trasmetti il rendiconto dalla piattaforma servizi.lavoro.gov.it entro il '.$due.'.',
                'pubblicazione' => '5 per mille '.$a['tax_year'].': pubblica il rendiconto sul sito entro il '.$due.'.',
                default => '5 per mille '.$a['tax_year'].': '.($a['status'] === FivePerMilleRules::OVERDUE ? 'rendiconto scaduto il ' : 'rendiconto da fare entro il ').$due.'.',
            };
            $out[] = HomeItem::todo($title, '/gestionale/cinque-per-mille', $a['status'] === FivePerMilleRules::OVERDUE || $a['due'] < now('Europe/Rome')->toDateString() ? 'danger' : 'warn', 'Apri il 5 per mille', 35);
        }

        return $out;
    }
}
