<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Rapporto di lavoro sportivo di una persona.
 *
 * @property string $id
 * @property string $person_id
 * @property string $kind
 * @property string $role
 * @property string $role_detail
 * @property string $starts_on
 * @property string|null $ends_on
 * @property string $fee_note
 * @property string|null $communicated_on
 */
final class Contract extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_contracts';

    /** @var list<string> */
    protected $fillable = ['person_id', 'kind', 'role', 'role_detail', 'starts_on', 'ends_on', 'fee_note', 'communicated_on'];
}
