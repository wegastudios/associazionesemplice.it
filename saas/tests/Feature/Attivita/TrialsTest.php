<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Rules\PaymentCalc;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\TrialService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;

// Prova gratuita dei corsi e primo mese in proporzione (dal plugin, Trials.php). Dati inventati.
// Per non dipendere dal giorno in cui girano, le prove fissano la data a mercoledì 18 marzo 2026.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-18 10:00:00'));
    $this->org = $this->createOrg('Polisportiva Alfa');
});

/** Corso mensile del lunedì e del mercoledì, con 2 giorni di prova. */
function trialCourse(array $over = []): Activity
{
    return app(ActivityService::class)->save(null, $over + [
        'name' => 'Yoga', 'kind' => 'course', 'social_year' => '2026', 'billing' => 'monthly', 'fee_cents' => 4000,
        'weekdays' => [1, 3], 'trial_days' => 2, 'first_month' => 'share',
    ]);
}

it('la quota in proporzione è come nel plugin: lezioni che restano su quelle del mese, mai oltre la quota intera', function (): void {
    expect(PaymentCalc::share(4000, 3, 9))->toBe(1333)
        ->and(PaymentCalc::share(4000, 9, 9))->toBe(4000)
        ->and(PaymentCalc::share(4000, 0, 9))->toBe(0)
        ->and(PaymentCalc::share(4000, 5, 0))->toBe(4000);
});

it('un non socio fa la prova solo con la presa visione dell\'avviso sull\'assicurazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $yoga = trialCourse();
        $gino = Person::create(['type' => 'guest', 'first_name' => 'Gino', 'last_name' => 'Bianchi', 'host_person_id' => Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id, 'phone' => '333 1234567']);
        $t = app(TrialService::class);

        expect(fn () => $t->add($yoga->id, $gino->id, '2026-03-16', false, null))->toThrow(ActivityError::class, 'non è coperto dall\'assicurazione');
        expect($t->add($yoga->id, $gino->id, '2026-03-16', true, null))->toBe('');

        $row = DB::table('app.trials')->where('person_id', $gino->id)->first();
        expect($row->insurance_ack_at)->not->toBeNull()
            ->and(DB::table('audit.log')->where('action', 'trial.added')->exists())->toBeTrue();
    });
});

it('per un socio in regola non serve la presa visione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $yoga = trialCourse();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        app(MembershipService::class)->renewWithPayment($anna->id, Account::query()->sole()->id, 3000);

        // La tessera vale dal giorno del pagamento (oggi): la prova di oggi è coperta.
        expect(app(TrialService::class)->add($yoga->id, $anna->id, '2026-03-18', false, null))->toBe('')
            ->and(DB::table('app.trials')->where('person_id', $anna->id)->value('insurance_ack_at'))->toBeNull();
    });
});

it('rifiuta le prove fuori regola e avvisa oltre i giorni previsti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $yoga = trialCourse();
        $eva = Person::create(['first_name' => 'Eva', 'last_name' => 'Verdi']);
        $t = app(TrialService::class);

        expect(fn () => $t->add($yoga->id, $eva->id, '2026-03-17', true, null))->toThrow(ActivityError::class, 'non ha lezione')
            ->and(fn () => $t->add($yoga->id, $eva->id, '2026-03-23', true, null))->toThrow(ActivityError::class, 'non in anticipo')
            ->and(fn () => $t->add(trialCourse(['name' => 'Pilates', 'trial_days' => 0])->id, $eva->id, '2026-03-16', true, null))->toThrow(ActivityError::class, 'non prevede giorni di prova');

        $t->add($yoga->id, $eva->id, '2026-03-02', true, null);
        expect(fn () => $t->add($yoga->id, $eva->id, '2026-03-02', true, null))->toThrow(ActivityError::class, 'già registrata');
        $t->add($yoga->id, $eva->id, '2026-03-04', true, null);
        expect($t->add($yoga->id, $eva->id, '2026-03-09', true, null))->toBe('Attenzione: ha già fatto la prova il 02/03/2026 e il 04/03/2026 e il corso ne prevede 2.');
    });
});

it('chi si iscrive nel mese della prova paga dal giorno della prova, e la prova poi non si toglie', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $yoga = trialCourse();
        $eva = Person::create(['first_name' => 'Eva', 'last_name' => 'Verdi']);
        $t = app(TrialService::class);
        $t->add($yoga->id, $eva->id, '2026-03-11', true, null);

        $e = app(ActivityService::class)->enroll($yoga->id, $eva->id, '2026-03');
        // Marzo 2026, lunedì e mercoledì: 2 4 9 11 16 18 23 25 30 = 9 lezioni; dall'11: 11 16 18 23 25 30 = 6.
        expect($e->trial_from)->toBe('2026-03-11')->and($e->trial_left)->toBe(6)->and($e->trial_total)->toBe(9);

        $status = collect(app(ActivityService::class)->status($yoga))->keyBy('person_id')[$eva->id];
        expect($status['summary']['total_due'])->toBe(2667);

        $trial = DB::table('app.trials')->where('person_id', $eva->id)->value('id');
        expect(fn () => $t->remove($trial, $yoga->id))->toThrow(ActivityError::class, 'paga da questo giorno');
        expect(fn () => $t->add($yoga->id, $eva->id, '2026-03-16', true, null))->toThrow(ActivityError::class, 'già iscritta');
    });
});

it('chi si iscrive a mese iniziato senza prova paga da oggi; con «mese intero» paga tutto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $eva = Person::create(['first_name' => 'Eva', 'last_name' => 'Verdi']);
        $share = trialCourse();
        $full = trialCourse(['name' => 'Pilates', 'first_month' => 'full']);
        $s = app(ActivityService::class);

        $e = $s->enroll($share->id, $eva->id, '2026-03');
        // Da mercoledì 18: 18 23 25 30 = 4 su 9.
        expect($e->trial_left)->toBe(4)->and($e->trial_total)->toBe(9)
            ->and(collect($s->status($share))->first()['summary']['total_due'])->toBe(1778);

        $e2 = $s->enroll($full->id, $eva->id, '2026-03');
        expect($e2->trial_from)->toBeNull()
            ->and(collect($s->status($full))->first()['summary']['total_due'])->toBe(4000);
    });
});

it('una prova registrata per errore si toglie, e le prove senza iscrizione sono in Bacheca', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $yoga = trialCourse();
        $eva = Person::create(['first_name' => 'Eva', 'last_name' => 'Verdi']);
        $t = app(TrialService::class);
        $t->add($yoga->id, $eva->id, '2026-03-16', true, null);

        expect($t->notEnrolled('2026-02-16'))->toHaveCount(1)
            ->and($t->notEnrolled('2026-02-16')[0]['name'])->toBe('Verdi Eva');

        $t->remove(DB::table('app.trials')->value('id'), $yoga->id);
        expect(DB::table('app.trials')->count())->toBe(0)
            ->and(DB::table('audit.log')->where('action', 'trial.removed')->exists())->toBeTrue();
    });
});

it('la segreteria registra la prova dalla scheda del corso', function (): void {
    $user = $this->createUser('segreteria@example.com', twoFactor: true);
    $this->addOperator($this->org, $user);
    [$yoga, $eva] = $this->orgContext()->run($this->org->id, fn (): array => [trialCourse(), Person::create(['first_name' => 'Eva', 'last_name' => 'Verdi'])]);

    $this->actingAs($user)->post("/gestionale/attivita/{$yoga->id}/prove", ['person_id' => $eva->id, 'date' => '2026-03-16', 'insurance_ack' => false])
        ->assertSessionHasErrors('ledger');
    $this->actingAs($user)->post("/gestionale/attivita/{$yoga->id}/prove", ['person_id' => $eva->id, 'date' => '2026-03-16', 'insurance_ack' => true])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Prova registrata.');

    $this->orgContext()->run($this->org->id, fn () => expect(Enrollment::query()->count())->toBe(0));
});
