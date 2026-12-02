<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un'assemblea dei soci (dal plugin, tabella assemblies). Lo stato e le regole stanno in Rules\AssemblyRules.
 *
 * @property string $id
 * @property string $kind
 * @property string $title
 * @property CarbonImmutable $first_call_at
 * @property CarbonImmutable|null $second_call_at
 * @property string|null $place
 * @property string|null $agenda
 * @property int $quorum_first
 * @property int $quorum_second
 * @property string $status
 * @property CarbonImmutable|null $convened_on
 * @property int $call_held
 * @property int|null $eligible_at_close
 * @property string|null $minutes_id
 * @property string|null $created_by
 * @property CarbonImmutable|null $deleted_at
 */
final class Assembly extends OrgModel
{
    protected $table = 'app.assemblies';

    /** @var list<string> */
    protected $fillable = ['kind', 'title', 'first_call_at', 'second_call_at', 'place', 'agenda', 'quorum_first', 'quorum_second', 'status', 'convened_on', 'call_held', 'eligible_at_close', 'minutes_id', 'created_by', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'first_call_at' => 'immutable_datetime', 'second_call_at' => 'immutable_datetime', 'convened_on' => 'immutable_date',
            'deleted_at' => 'immutable_datetime', 'quorum_first' => 'integer', 'quorum_second' => 'integer', 'call_held' => 'integer',
            'eligible_at_close' => 'integer',
        ];
    }
}
