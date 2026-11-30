<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseMonths;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonCreditYear;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Importi a favore, passo C6: scadenza, avvisi, chiusura degli scaduti, email a tutti gli iscritti (Q4), chiusura dell'anno
// (Q13). Lunedì e mercoledì, 10,00 € a lezione. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Circolo Kappa');
    [$this->yoga, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3]]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-03-02', ['2026-03'], 9000);

        return [$yoga, $anna];
    });
});

/** L'email partita verso $email, se c'è. */
function mailTo(string $email): ?GroupBookingNotification
{
    $found = null;
    Notification::assertSentOnDemand(GroupBookingNotification::class, function (GroupBookingNotification $n, array $channels, AnonymousNotifiable $to) use ($email, &$found): bool {
        if (($to->routes['mail'] ?? null) === $email) {
            $found = $n;
        }

        return true;
    });

    return $found;
}

it('chi non ha ancora pagato riceve l\'email del mese cambiato; senza email la riceve il tutore', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->sole()->id;
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']);
        $carlo = Person::create(['first_name' => 'Carlo', 'last_name' => 'Neri']);
        $daria = Person::create(['first_name' => 'Daria', 'last_name' => 'Neri', 'email' => 'daria@example.com']);
        DB::table('app.guardians')->insert(['org_id' => $this->org->id, 'person_id' => $carlo->id, 'guardian_person_id' => $daria->id]);
        foreach ([$bruno, $carlo] as $p) {
            app(MembershipService::class)->renewWithPayment($p->id, $cash, 3000);
            app(ActivityService::class)->enroll($this->yoga->id, $p->id, '2026-03');
        }
        app(ActivityService::class)->status($this->yoga->fresh()); // fissa il mese per tutti
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);

        expect(mailTo('bruno@example.com')?->lines[0])->toContain('Il contributo di marzo 2026 scende di 10,00 €')
            ->and(mailTo('daria@example.com')?->lines[0])->toContain('(per Carlo Neri)')
            ->and(mailTo('anna@example.com')?->lines[0])->toContain('restano a tuo favore');
    });
});

it('avvisa una volta sola 30 giorni prima della scadenza, poi lo scaduto si chiude senza toccare la prima nota', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(LessonCreditService::class);
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        expect($svc->expiryNotices('2026-12-15'))->toBe(0)
            ->and($svc->expiryNotices('2027-01-05'))->toBe(1)
            ->and($svc->expiryNotices('2027-01-06'))->toBe(0);
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Importo a favore in scadenza: Yoga'
            && str_contains($n->lines[0], 'fino al 31/01/2027'));

        expect($svc->expiredOpen())->toBe([]);
        $this->travelTo(new DateTimeImmutable('2027-02-01 09:00:00'));
        $tx = DB::table('app.transactions')->count();
        $open = $svc->expiredOpen();
        expect($open)->toHaveCount(1)->and($open[0]['label'])->toContain('Anna Verdi · Yoga · lezione del 11/03/2026 · 10,00 €')
            ->and($svc->closeExpired(null))->toBe([1, 1000])
            ->and($svc->expiredOpen())->toBe([])
            ->and(DB::table('app.lesson_credits')->value('expired_cents'))->toBe(1000)
            ->and(DB::table('app.lesson_credits')->value('note'))->toBe('scaduto: contributo per le attività dell\'associazione')
            ->and(DB::table('app.transactions')->count())->toBe($tx);
    });
});

it('alla chiusura dell\'anno avvisa degli importi aperti e li fotografa; alla riapertura la fotografia resta superata', function (): void {
    config(['saas.lessons_billing.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        $fy = DB::table('app.fiscal_years')->where('starts_on', '<=', '2026-03-11')->where('ends_on', '>=', '2026-03-11')->first();
        $notes = app(LessonCreditYear::class)->notes((int) $fy->year, (string) $fy->starts_on, (string) $fy->ends_on);
        expect($notes)->toHaveCount(1)->and($notes[0])->toContain('1 importo a favore dei corsi a lezioni (10,00 €) è ancora aperto');

        $this->travelTo(new DateTimeImmutable('2027-01-10 09:00:00'));
        app(FiscalYearService::class)->close((int) $fy->year);
        $snap = DB::table('app.lesson_credit_snapshots')->where('fiscal_year', $fy->year)->first();
        $rows = json_decode((string) $snap->rows, true);
        expect($rows)->toHaveCount(1)->and($rows[0]['cents'])->toBe(1000)->and($rows[0]['member'])->toBeTrue();

        app(FiscalYearService::class)->reopen((int) $fy->year, 'Correzione');
        expect(DB::table('app.lesson_credit_snapshots')->whereNull('superseded_at')->count())->toBe(0);
    });
});

it('la chiusura degli scaduti dall\'elenco vuole la spunta di conferma', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);

    $this->actingAs($op)->post('/gestionale/attivita/a-favore/scaduti/chiudi', [])->assertSessionHasErrors('confirm');
    $this->actingAs($op)->post('/gestionale/attivita/a-favore/scaduti/chiudi', ['confirm' => '1'])->assertSessionHas('status', 'Nessun importo scaduto da chiudere.');
});

it('«Ricalcola il mese» manda una email a chi cambia il dovuto, una per mese', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->sole()->id;
        $base = ['name' => 'Pilates', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'billing' => 'lessons', 'fee_cents' => 1000];
        $pilates = app(ActivityService::class)->save(null, $base + ['weekdays' => [1]]);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']);
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        app(ActivityService::class)->enroll($pilates->id, $bruno->id, '2026-03');
        app(ActivityService::class)->status($pilates->fresh()); // marzo fissato: 5 lunedì
        app(ActivityService::class)->save($pilates->id, $base + ['weekdays' => [1, 3]]);

        expect(app(CourseMonths::class)->recalc($pilates->fresh(), '2026-03'))->toBe(9)
            ->and(mailTo('bruno@example.com')?->lines[0])->toContain('Il contributo di marzo 2026 sale di 40,00 €: si pagano 4 lezioni in più.');
    });
});
