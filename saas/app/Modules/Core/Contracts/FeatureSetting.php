<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * L'impostazione di una funzione per un'associazione (tabella core.org_features). Nessuna impostazione = segue il valore
 * globale. «Accesa anche fuori piano» salta il controllo del piano (solo per l'associazione di prova interna).
 */
enum FeatureSetting: string
{
    case On = 'on';
    case Off = 'off';
    case OnAnyPlan = 'on_any_plan';

    public function label(): string
    {
        return match ($this) {
            self::On => 'Accesa',
            self::Off => 'Spenta',
            self::OnAnyPlan => 'Accesa anche fuori piano',
        };
    }

    public function isOn(): bool
    {
        return $this !== self::Off;
    }
}
