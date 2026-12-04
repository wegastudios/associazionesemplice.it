<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Una risposta di una votazione, con il suo contatore: nel voto segreto è l'unica traccia della scelta.
 *
 * @property string $id
 * @property string $poll_id
 * @property string $label
 * @property int $sort_order
 * @property int $votes
 */
final class PollOption extends OrgModel
{
    public $timestamps = false;

    protected $table = 'app.poll_options';

    /** @var list<string> */
    protected $fillable = ['poll_id', 'label', 'sort_order', 'votes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'votes' => 'integer'];
    }
}
