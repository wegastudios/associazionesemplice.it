<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Compensi sportivi dell'anno percepiti da altri soggetti, dichiarati dalla persona (contano per le soglie).
 *
 * @property string $id
 * @property string $person_id
 * @property int $year
 * @property int $other_cents
 * @property string $declared_on
 * @property string|null $signed_on
 */
final class OtherIncome extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_other_income';

    /** @var list<string> */
    protected $fillable = ['person_id', 'year', 'other_cents', 'declared_on', 'signed_on'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['year' => 'integer', 'other_cents' => 'integer'];
    }
}
