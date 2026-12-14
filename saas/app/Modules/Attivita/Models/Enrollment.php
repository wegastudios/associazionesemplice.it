<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;
use Illuminate\Database\Eloquent\Builder;

/**
 * Iscrizione di una persona a un'attività: per un corso le mensilità sono dovute da start_month fino a end_month
 * (o finché è attiva). Non si cancella: si chiude con end_month, i pagamenti restano.
 *
 * Primo mese in proporzione (corsi mensili con «first_month» = share): trial_from è il giorno da cui si paga, trial_left
 * le lezioni dal quel giorno e trial_total quelle del mese, fissati all'iscrizione. Vuoti = mese intero.
 *
 * paid_by / paid_by_until: chi ha iscritto un altro socio adulto ne paga i mesi fino a paid_by_until compreso (il primo).
 *
 * @property string $id
 * @property string $activity_id
 * @property string $person_id
 * @property string $start_month
 * @property string|null $end_month
 * @property string|null $fee_note
 * @property string|null $price_list
 * @property string|null $trial_from
 * @property int|null $trial_left
 * @property int|null $trial_total
 * @property string|null $paid_by
 * @property string|null $paid_by_until
 * @property string|null $cancelled_at
 */
final class Enrollment extends OrgModel
{
    use Audited;

    protected $table = 'app.enrollments';

    /** @var list<string> */
    protected $fillable = ['activity_id', 'person_id', 'start_month', 'end_month', 'fee_note', 'price_list', 'trial_from', 'trial_left', 'trial_total', 'paid_by', 'paid_by_until'];

    /** Le iscrizioni cancellate (passo R2) restano nel database ma per il resto del gestionale non ci sono più. */
    public const NOT_CANCELLED = 'not_cancelled';

    protected static function booted(): void
    {
        parent::booted();
        self::addGlobalScope(self::NOT_CANCELLED, static function (Builder $query): void {
            $query->whereNull($query->getModel()->qualifyColumn('cancelled_at'));
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['trial_left' => 'integer', 'trial_total' => 'integer'];
    }

    /** Chi paga questo mese al posto di chi partecipa (dal plugin, month_payer): null = la persona stessa. */
    public function monthPayer(string $month): ?string
    {
        return $this->paid_by !== null && $this->paid_by !== $this->person_id && $this->paid_by_until !== null && $month <= $this->paid_by_until ? $this->paid_by : null;
    }
}
