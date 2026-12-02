<?php

declare(strict_types=1);

namespace App\Modules\Sport\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Tessera di un socio presso un ente (numero, tipo, stagione, scadenza, costo).
 *
 * @property string $id
 * @property string $person_id
 * @property string $body
 * @property string $body_label
 * @property string $card_number
 * @property string $card_type
 * @property string $season
 * @property string|null $issued_on
 * @property string|null $expires_on
 * @property int|null $cost_cents
 * @property CarbonImmutable|null $deleted_at
 */
final class BodyCard extends OrgModel
{
    use Audited;

    protected $table = 'app.sport_cards';

    /** @var list<string> */
    protected $fillable = ['person_id', 'body', 'body_label', 'card_number', 'card_type', 'season', 'issued_on', 'expires_on', 'cost_cents', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cost_cents' => 'integer', 'deleted_at' => 'immutable_datetime'];
    }
}
