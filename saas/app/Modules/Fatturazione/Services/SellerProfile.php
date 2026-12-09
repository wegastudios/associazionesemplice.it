<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Rules\InvoiceFiscalRules;

/** Il cedente (l'associazione) dai Dati dell'ente: denominazione, partita IVA, codice fiscale e sede legale. */
final readonly class SellerProfile
{
    public function __construct(
        private OrgSettings $settings,
        private FiscalRules $rules,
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

    /** Regime fiscale di partenza dell'ente, dalle regole fiscali («Regole fiscali», valido dal) alla data indicata (oggi se manca). L'operatore può cambiarlo sulla fattura. */
    public function regime(?string $date = null): string
    {
        return $this->rules->choice(InvoiceFiscalRules::REGIME, $date);
    }

    private function text(string $key): ?string
    {
        $v = $this->settings->get('ente.'.$key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
