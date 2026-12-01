<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Demo;

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\LessonCalendar;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\CourseCoins;
use App\Modules\Crediti\Contracts\Credits;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Dati finti per provare sulla demo i corsi a lezioni effettive, l'importo a favore, la moneta nei corsi e il fondo
 * dell'istruttore (passi C, D, E; decisione dell'Audit del 30/11/2026). Solo l'anno in corso e solo con gli interruttori
 * accesi: un corso «Acquagym» a lezioni con referente volontario e quota del 20%, iscritti dal mese in corso, quasi
 * tutti con il mese pagato (due in moneta, se la moneta è accesa), una lezione annullata nel mese.
 */
final readonly class DemoLessonsAndFunds implements DemoSeeder
{
    public function __construct(
        private ActivityService $activities,
        private Ledger $ledger,
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
    ) {}

    public function order(): int
    {
        return 25; // dopo i corsi e le persone
    }

    public function seed(string $orgId): void
    {
        if (! $this->features->enabled(Feature::LessonsBilling, $orgId)) {
            return;
        }
        $cash = $this->ledger->openAccounts()[0]['id'] ?? null;
        $c = $this->db->connection($this->context->require()->connection);
        $volunteer = $c->table('app.people')->where('type', 'volunteer')->whereNull('deleted_at')->orderBy('card_number')->value('id');
        $people = array_values(array_filter($c->table('app.people')->whereIn('type', ['ordinary', 'founder'])->whereNull('deleted_at')->orderBy('card_number')->limit(14)->pluck('id')->all(), is_string(...)));
        if (! is_string($cash) || $people === []) {
            return;
        }
        $year = DemoScale::currentYear();
        $month = now('Europe/Rome')->format('Y-m');
        $funds = $this->features->enabled(Feature::Funds, $orgId) && is_string($volunteer);
        $coins = app()->bound(Credits::class) && app(Credits::class)->enabled();
        $acqua = $this->activities->save(null, [
            'name' => 'Acquagym (a lezioni)', 'kind' => 'course', 'social_year' => $year.'/'.($year + 1), 'billing' => 'lessons', 'fee_cents' => 900,
            'weekdays' => [2, 4], 'red_days' => true, 'instructor_person_id' => is_string($volunteer) ? $volunteer : null,
            'credit_price' => $coins ? 1 : null,
            ...($funds ? ['fund_mode' => 'percent', 'fund_value' => 2000] : []),
        ]);
        if (! in_array($month, $this->activities->year($acqua)['months'], true)) {
            return;
        }
        foreach ($people as $k => $person) {
            try {
                $this->activities->enroll($acqua->id, $person, $month);
            } catch (Throwable) {
                continue;
            }
            if ($k >= 11) {
                continue; // tre iscritti non hanno ancora pagato il mese
            }
            if ($coins && $k < 2) {
                // Due soci pagano il mese nella moneta interna: prima ricevono un piccolo saldo (rettifica della segreteria).
                try {
                    app(Credits::class)->grant($person, 20, 'Saldo di prova della demo');
                    app(CourseCoins::class)->pay($acqua->id, $person, $month, $person, null);

                    continue;
                } catch (Throwable) {
                    // se non riesce, paga in euro come gli altri
                }
            }
            try {
                $this->activities->collect($acqua->id, $person, $cash, now('Europe/Rome')->toDateString(), [$month], null, $k % 2 === 0 ? PaymentMethod::Cash : PaymentMethod::BankTransfer);
            } catch (Throwable) {
                continue;
            }
        }
        // Una lezione del mese annullata (la prossima, o l'ultima già passata): nasce l'importo a favore per chi aveva pagato.
        $today = now('Europe/Rome')->toDateString();
        $dates = LessonCalendar::dates($acqua->fresh() ?? $acqua, null, null, $month.'-01', date('Y-m-t', (int) strtotime($month.'-01')));
        $future = array_values(array_filter($dates, static fn (string $d): bool => $d > $today));
        $past = array_values(array_filter($dates, static fn (string $d): bool => $d < $today));
        $date = $future[0] ?? ($past !== [] ? $past[count($past) - 1] : null);
        if ($date !== null) {
            try {
                app(LessonExceptionService::class)->cancel($acqua->id, $date, false, 'Piscina chiusa per manutenzione', false, null);
            } catch (Throwable) {
                // niente lezione annullata: la demo resta comunque provabile
            }
        }
    }
}
