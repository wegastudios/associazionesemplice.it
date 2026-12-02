<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Affiliazione dell'associazione a un ente (CONI/RAS, ente di promozione sportiva): codice, stagione, scadenza, costo.
 *
 * @property string $id
 * @property string $body
 * @property string $body_label
 * @property string $code
 * @property string $disciplines
 * @property string $season
 * @property string|null $expires_on
 * @property int|null $cost_cents
 * @property CarbonImmutable|null $deleted_at
 */
final class Affiliation extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_affiliations';

    /** @var list<string> */
    protected $fillable = ['body', 'body_label', 'code', 'disciplines', 'season', 'expires_on', 'cost_cents', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cost_cents' => 'integer', 'deleted_at' => 'immutable_datetime'];
    }
}
