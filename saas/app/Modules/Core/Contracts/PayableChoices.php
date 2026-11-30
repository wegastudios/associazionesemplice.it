<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Voci che un socio può scegliere di pagare online ma che non sono dovute (per esempio un pacchetto della moneta interna).
 * Nella pagina dei pagamenti stanno a parte e non sono spuntate; all'incasso le registra il modulo che le possiede, con
 * PayableDues::settle (le chiavi sono sue: owns()). Ogni modulo le registra con il tag PayableChoices::CHOICES_TAG.
 *
 * @phpstan-import-type Due from PayableDues
 */
interface PayableChoices
{
    public const CHOICES_TAG = 'saas.payable-choices';

    /**
     * Le voci che queste persone possono scegliere ora.
     *
     * @param  list<string>  $personIds
     * @return list<Due>
     */
    public function choices(array $personIds): array;
}
