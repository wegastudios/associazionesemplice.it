<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Richiesta di iscrizione a un corso dall'area soci (dal plugin, event_requests con session_id = 0): la segreteria la approva
 * o la rifiuta. $booked_by è chi l'ha chiesta per un'altra persona; $group_key unisce le richieste inviate insieme.
 *
 * @property string $id
 * @property string $activity_id
 * @property string $person_id
 * @property string|null $booked_by
 * @property string|null $group_key
 * @property string|null $slot turno fisso chiesto («4|10:30», corsi a turni)
 * @property string $status waiting|approved|rejected
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decided_by
 * @property CarbonImmutable $created_at
 */
final class EnrollmentRequest extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.enrollment_requests';

    /** @var list<string> */
    protected $fillable = ['activity_id', 'person_id', 'booked_by', 'group_key', 'status', 'decided_at', 'decided_by', 'slot'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** Chi ha fatto la richiesta: chi l'ha chiesta per la persona, altrimenti la persona stessa. */
    public function requester(): string
    {
        return $this->booked_by ?? $this->person_id;
    }
}
