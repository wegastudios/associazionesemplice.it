<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Demo;

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\EventStaffService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Un evento con prenotazioni per la demo: senza, prenotati, «Cedi il posto», lista d'attesa, ore per pagare e gestori non si
 * vedevano. Tre date (oggi, fra una e due settimane): quella di mezzo è piena, con la lista d'attesa. Il socio di «Entra come
 * socio» è tra i gestori (con l'incasso sul posto) e ha un posto già pagato nell'ultima data, da cedere o disdire.
 */
final readonly class DemoBookableEvent implements DemoSeeder
{
    public const NAME = 'Laboratorio di cucina';

    public function __construct(
        private ActivityService $activities,
        private SessionService $sessions,
        private EventStaffService $staff,
        private Ledger $ledger,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function order(): int
    {
        return 26; // dopo i corsi e le persone
    }

    public function seed(string $orgId): void
    {
        $cash = $this->ledger->openAccounts()[0]['id'] ?? null;
        $c = $this->db->connection($this->context->require()->connection);
        $member = $c->table('app.people')->where('email', DemoScale::memberEmail())->whereNull('deleted_at')->value('id');
        $volunteer = $c->table('app.people')->where('type', 'volunteer')->whereNull('deleted_at')->orderBy('card_number')->value('id');
        $people = array_values(array_filter($c->table('app.people')->where('type', 'ordinary')->whereNull('deleted_at')->orderBy('card_number')->limit(12)->pluck('id')->all(),
            static fn (mixed $id): bool => is_string($id) && $id !== $member));
        if (! is_string($cash) || count($people) < 8) {
            return;
        }
        $year = DemoScale::currentYear();
        $event = $this->activities->save(null, [
            'name' => self::NAME, 'kind' => 'recurring', 'social_year' => $year.'/'.($year + 1), 'fee_cents' => 2000, 'guest_fee_cents' => 2500, 'vat_rate' => 10,
            'location' => 'Cucina della sede', 'hold_hours' => 48, 'ticket_qr' => true, 'cancellable' => true, 'cancel_policy' => '48h',
            'instructor_person_id' => is_string($volunteer) ? $volunteer : null,
        ]);
        if (is_string($member)) {
            $this->staff->add($event->id, $member, true);
        }
        $today = now('Europe/Rome');
        // Per ogni data: i posti, chi è prenotato e quanti di loro hanno già pagato.
        $dates = [
            [$today->toDateString(), 12, array_slice($people, 0, 6), 4],
            [$today->addDays(7)->toDateString(), 4, array_slice($people, 2, 4), 2],
            [$today->addDays(14)->toDateString(), 12, is_string($member) ? [$member, ...array_slice($people, 0, 3)] : array_slice($people, 0, 3), 1],
        ];
        foreach ($dates as [$day, $seats, $booked, $paid]) {
            try {
                $this->sessions->addDates($event->id, $day, null, false, '18:00', '20:00', null, $seats);
            } catch (Throwable) {
                continue; // a fine agosto le date cadono nell'anno dopo
            }
            $session = $c->table('app.activity_sessions')->where('activity_id', $event->id)->where('session_date', $day)->value('id');
            if (! is_string($session)) {
                continue;
            }
            foreach ($booked as $k => $person) {
                try {
                    $booking = $this->sessions->book($session, $person);
                    if ($k < $paid) {
                        $this->sessions->collect($booking->id, $cash, $today->toDateString(), null, PaymentMethod::Cash);
                    }
                } catch (Throwable) {
                    continue; // per esempio un socio sospeso
                }
            }
            if (count($booked) === $seats) {
                foreach (array_slice($people, 6, 2) as $person) {
                    try {
                        $this->sessions->waitlistJoin($session, $person);
                    } catch (Throwable) {
                        continue;
                    }
                }
            }
        }
    }
}
