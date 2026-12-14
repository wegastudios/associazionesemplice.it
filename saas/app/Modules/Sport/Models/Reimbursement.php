<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Rimborso forfettario a un volontario sportivo, con evento e delibera. Fuori dai calcoli del lavoro sportivo.
 *
 * @property string $id
 * @property string $person_id
 * @property string $paid_on
 * @property string $event_name
 * @property string $resolution
 * @property int $amount_cents
 * @property string $notes
 */
final class Reimbursement extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_reimbursements';

    /** @var list<string> */
    protected $fillable = ['person_id', 'paid_on', 'event_name', 'resolution', 'amount_cents', 'notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}
