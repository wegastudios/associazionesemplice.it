<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un socio presente di persona a un'assemblea (registro presenze).
 *
 * @property string $id
 * @property string $assembly_id
 * @property string $person_id
 * @property CarbonImmutable $marked_at
 */
final class AssemblyAttendee extends OrgModel
{
    public $timestamps = false;

    protected $table = 'app.assembly_attendees';

    /** @var list<string> */
    protected $fillable = ['assembly_id', 'person_id', 'marked_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['marked_at' => 'immutable_datetime'];
    }
}
