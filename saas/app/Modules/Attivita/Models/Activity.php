<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Audit\Contracts\Audited;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Corso o evento di un anno sociale: è anche il centro di costo dei movimenti della prima nota.
 *
 * @property string $id
 * @property string $name
 * @property ActivityKind $kind
 * @property string $social_year
 * @property Billing $billing
 * @property int $fee_cents
 * @property int|null $guest_fee_cents
 * @property int|null $vat_rate
 * @property int|null $hold_hours
 * @property string|null $instructor_person_id
 * @property list<int> $weekdays
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property string|null $location
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property list<array{key: string, label: string, cents: int, entries: int}> $price_lists
 * @property string|null $resource_id
 * @property bool $no_resource
 * @property bool $occupy_on_booking
 * @property string|null $resource_block
 * @property string|null $resource_block_label
 * @property int $trial_days giorni di prova gratuiti (0 = nessuno)
 * @property int|null $credit_price prezzo nella moneta interna (vuoto = non si paga in moneta)
 * @property bool $red_days nessuna lezione nei giorni festivi e di chiusura
 * @property string $red_periods i periodi in cui la scelta è accesa («dal:al,dal:»)
 * @property string $first_month «share» (chi si iscrive a mese iniziato paga in proporzione) o «full»
 * @property string|null $fund_mode parte per il rimborso del referente: «fixed» o «percent» (passo E2)
 * @property int|null $fund_value centesimi (fisso) o centesimi di punto (percentuale)
 * @property array<int, array<string, mixed>> $schedule orario settimanale dei corsi (Rules\CourseSchedule)
 * @property int $slot_minutes durata dei turni degli eventi con prenotazioni (0 = senza turni)
 * @property string|null $slot_mode «single» (un turno, una prenotazione) o «seats» (posti per turno)
 * @property string|null $slot_book corsi a turni: «fixed» turno fisso all'iscrizione, «weekly» turno da prenotare per lezione
 * @property int $slot_seats corsi a turni con slot_mode «seats»: posti per turno
 * @property bool $cancellable evento a pagamento che il socio può annullare o spostare da solo, entro cancel_policy (Rules CancelPolicy)
 * @property bool $ticket_qr biglietto QR per ogni prenotazione (solo eventi con prenotazioni), spento di partenza
 * @property string|null $cancel_policy «24h», «48h» o «7d» prima dell'inizio (vuoto = 48 ore)
 * @property string|null $sport sport dell'attività (add-on Sport), per le tessere degli enti
 * @property string|null $discipline disciplina dell'attività (add-on Sport), per le tessere degli enti
 */
final class Activity extends OrgModel
{
    use Audited;

    protected $table = 'app.activities';

    /** @var list<string> */
    protected $fillable = [
        'name', 'kind', 'social_year', 'billing', 'fee_cents', 'guest_fee_cents', 'instructor_person_id', 'weekdays',
        'starts_on', 'ends_on', 'location', 'notes', 'price_lists', 'resource_id', 'no_resource', 'occupy_on_booking', 'vat_rate', 'hold_hours',
        'resource_block', 'resource_block_label', 'trial_days', 'first_month', 'credit_price', 'red_days', 'red_periods', 'fund_mode', 'fund_value',
        'schedule', 'slot_minutes', 'slot_mode', 'slot_book', 'slot_seats', 'cancellable', 'cancel_policy', 'ticket_qr', 'sport', 'discipline',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => ActivityKind::class,
            'billing' => Billing::class,
            'fee_cents' => 'integer',
            'guest_fee_cents' => 'integer',
            'vat_rate' => 'integer',
            'hold_hours' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'archived_at' => 'immutable_datetime',
            'price_lists' => 'array',
            'no_resource' => 'boolean',
            'occupy_on_booking' => 'boolean',
            'trial_days' => 'integer',
            'credit_price' => 'integer',
            'red_days' => 'boolean',
            'cancellable' => 'boolean',
            'ticket_qr' => 'boolean',
            'fund_value' => 'integer',
            'schedule' => 'array',
            'slot_minutes' => 'integer',
            'slot_seats' => 'integer',
        ];
    }

    /**
     * I giorni delle lezioni (1 = lunedì … 7 = domenica), in PostgreSQL come smallint[].
     *
     * @return Attribute<list<int>, list<int>>
     */
    protected function weekdays(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $v): array => is_string($v) && trim($v, '{}') !== ''
                ? array_values(array_map(static fn (string $d): int => (int) $d, explode(',', trim($v, '{}'))))
                : [],
            set: static function (mixed $v): string {
                $days = [];
                foreach (is_array($v) ? $v : [] as $d) {
                    if (is_int($d) && $d >= 1 && $d <= 7) {
                        $days[$d] = $d;
                    }
                }
                ksort($days);

                return '{'.implode(',', $days).'}';
            },
        );
    }

    /** Il mese da cui è dovuto il contributo: l'inizio dell'attività, se c'è. */
    public function firstMonth(): ?string
    {
        return $this->starts_on?->format('Y-m');
    }
}
