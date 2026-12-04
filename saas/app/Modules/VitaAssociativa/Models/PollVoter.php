<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Chi ha votato (non cosa). Una riga per votazione e persona: il database non accetta due voti della stessa persona.
 *
 * @property string $id
 * @property string $poll_id
 * @property string $person_id
 * @property CarbonImmutable $voted_at
 */
final class PollVoter extends OrgModel
{
    public $timestamps = false;

    protected $table = 'app.poll_voters';

    /** @var list<string> */
    protected $fillable = ['poll_id', 'person_id', 'voted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['voted_at' => 'immutable_datetime'];
    }
}
