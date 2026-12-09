<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Rules\InvoiceRules;

/** Il cedente (l'associazione) dai Dati dell'ente: denominazione, partita IVA, codice fiscale e sede legale. */
final readonly class SellerProfile
{
    public function __construct(
        private OrgSettings $settings,
        private CurrentOperator $operator,
        private OrgContext $context,
        private OrgDirectory $directory,
    ) {}

    /** Il nome dell'associazione: quello dell'operatore; da console (nessun operatore) quello dell'anagrafica. */
    private function orgName(): ?string
    {
        $name = $this->operator->get()?->orgName;
        if ($name !== null) {
            return $name;
        }
        $slug = $this->directory->slug($this->context->require()->id);

        return $slug === null ? null : ($this->directory->activeBySlug($slug)['name'] ?? null);
    }

    public function party(): Party
    {
        $vat = $this->text('vat');
        $province = $this->text('province');

        return new Party(
            name: $this->orgName(),
            firstName: null,
            lastName: null,
            vatId: $vat === null ? null : preg_replace('/\D/', '', $vat),
            fiscalCode: $this->text('tax_code') === null ? null : strtoupper((string) $this->text('tax_code')),
            street: (string) $this->text('address'),
            streetNumber: null,
            zip: (string) $this->text('zip'),
            city: (string) $this->text('city'),
            province: $province === null ? null : strtoupper($province),
        );
    }

    /** Regime fiscale di partenza dell'ente: l'ultimo scelto su una fattura, altrimenti l'ordinario. L'operatore può cambiarlo sulla fattura. */
    public function regime(): string
    {
        $saved = $this->settings->get('fatturazione.regime');

        return is_string($saved) && in_array($saved, InvoiceRules::REGIMES, true) ? $saved : 'RF01';
    }

    /** Ricorda il regime scelto dall'ente (lo sceglie l'ente, non noi): sarà quello di partenza delle prossime fatture. */
    public function rememberRegime(string $regime): void
    {
        if (in_array($regime, InvoiceRules::REGIMES, true) && $regime !== $this->regime()) {
            $this->settings->set('fatturazione.regime', $regime);
        }
    }

    private function text(string $key): ?string
    {
        $v = $this->settings->get('ente.'.$key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
