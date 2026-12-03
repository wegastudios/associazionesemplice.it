<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Quante unità un modulo ha consumato oltre la quota compresa nel periodo, per un'associazione (per le ricariche, che si
 * consumano dopo la quota). I moduli con ricariche si registrano con il tag RechargeUsage::TAG; il resoconto dei consumi
 * al portale le raccoglie. Lavora da sé nel contesto dell'associazione.
 */
interface RechargeUsage
{
    public const TAG = 'saas.recharge-usage';

    /** L'add-on: `einvoice`, `communications` o `site`. */
    public function for(): string;

    public function usedOverQuota(string $orgId): int;
}
