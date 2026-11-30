<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Funds;

use App\Modules\Attivita\Models\Activity;
use App\Modules\Contabilita\Contracts\FundRules;

/**
 * La regola del fondo di un'attività per la prima nota (passo E2): quota fissa o percentuale per il referente. Il nome del
 * fondo è quello dell'attività; il nome del volontario si aggiunge alla lettura, così l'anonimizzazione non lascia nomi.
 */
final readonly class ActivityFundRules implements FundRules
{
    public function ruleFor(string $activityId): ?array
    {
        $a = Activity::query()->find($activityId);
        if (! $a instanceof Activity || $a->fund_mode === null || $a->fund_value === null || $a->instructor_person_id === null) {
            return null;
        }

        return ['mode' => $a->fund_mode, 'value' => $a->fund_value, 'person_id' => $a->instructor_person_id, 'name' => $a->name];
    }
}
