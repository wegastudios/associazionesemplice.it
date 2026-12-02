<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Polizza assicurativa di un volontario.
 *
 * @property string $id
 * @property string $person_id
 * @property string $company
 * @property string $policy_no
 * @property string $valid_from
 * @property string $valid_to
 * @property string $notes
 */
final class Policy extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_insurance';

    /** @var list<string> */
    protected $fillable = ['person_id', 'company', 'policy_no', 'valid_from', 'valid_to', 'notes'];
}
