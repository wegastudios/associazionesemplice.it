<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Iscrizione di una persona a un'attività: per un corso le mensilità sono dovute da start_month fino a end_month
 * (o finché è attiva). Non si cancella: si chiude con end_month, i pagamenti restano.
 *
 * Primo mese in proporzione (corsi mensili con «first_month» = share): trial_from è il giorno da cui si paga, trial_left
 * le lezioni dal quel giorno e trial_total quelle del mese, fissati all'iscrizione. Vuoti = mese intero.
 *
 * @property string $id
 * @property string $activity_id
 * @property string $person_id
 * @property string $start_month
 * @property string|null $end_month
 * @property string|null $fee_note
 * @property string|null $trial_from
 * @property int|null $trial_left
 * @property int|null $trial_total
 */
final class Enrollment extends OrgModel
{
    use Audited;

    protected $table = 'app.enrollments';

    /** @var list<string> */
    protected $fillable = ['activity_id', 'person_id', 'start_month', 'end_month', 'fee_note', 'trial_from', 'trial_left', 'trial_total'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['trial_left' => 'integer', 'trial_total' => 'integer'];
    }
}
