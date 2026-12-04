<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * La scheda di un voto palese (chi ha scelto cosa). Nel voto segreto non si scrive mai.
 *
 * @property string $id
 * @property string $poll_id
 * @property string $option_id
 * @property string $person_id
 */
final class PollVote extends OrgModel
{
    public $timestamps = false;

    protected $table = 'app.poll_votes';

    /** @var list<string> */
    protected $fillable = ['poll_id', 'option_id', 'person_id'];
}
