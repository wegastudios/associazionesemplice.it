<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Compenso pagato a una persona, con la divisione calcolata (imponibile, esente, base contributiva, ritenuta, netto).
 *
 * @property string $id
 * @property string $contract_id
 * @property string $person_id
 * @property string $paid_on
 * @property int $gross_cents
 * @property int $prior_cents
 * @property int $taxable_cents
 * @property int $exempt_cents
 * @property int $contribution_base_cents
 * @property int $withholding_cents
 * @property int $net_cents
 * @property string $notes
 */
final class Payment extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_payments';

    /** @var list<string> */
    protected $fillable = ['contract_id', 'person_id', 'paid_on', 'gross_cents', 'prior_cents', 'taxable_cents', 'exempt_cents', 'contribution_base_cents', 'withholding_cents', 'net_cents', 'notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['gross_cents' => 'integer', 'prior_cents' => 'integer', 'taxable_cents' => 'integer', 'exempt_cents' => 'integer',
            'contribution_base_cents' => 'integer', 'withholding_cents' => 'integer', 'net_cents' => 'integer'];
    }
}
