<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * La regola del fondo di un'attività (passo E2), letta dalla prima nota a ogni incasso: la implementa il modulo Attività.
 */
interface FundRules
{
    /**
     * La parte da accantonare per il referente, o null se l'attività non ne ha (o non ha referente).
     *
     * @return array{mode: string, value: int, person_id: string, name: string}|null
     */
    public function ruleFor(string $activityId): ?array;
}
