<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;

/** Vedi AddOns: interruttore di rilascio e pacchetto comprato. I diritti sono letti da Entitlements (una copia per richiesta). */
final readonly class AddOnGate implements AddOns
{
    public function __construct(
        private Features $features,
        private Entitlements $entitlements,
        private OrgContext $context,
    ) {}

    public function enabled(Feature $feature, ?string $orgId = null): bool
    {
        $orgId ??= $this->context->current()?->id;
        if (! $this->features->enabled($feature, $orgId)) {
            return false;
        }
        $package = $feature->package();
        if ($package === null) {
            return true;
        }
        if ($orgId === null) {
            return false;
        }

        if ($this->features->ignoresPlan($feature, $orgId)) {
            return true;
        }
        $rights = $this->entitlements->for($orgId);

        // Associazione senza abbonamento dal portale (creata a mano dalla piattaforma: nessun cliente pagante): non ha
        // comprato niente, decide solo l'interruttore, che la piattaforma accende per lei. I clienti hanno sempre rev > 0.
        return $rights->rev === 0 || $rights->has($package);
    }
}
