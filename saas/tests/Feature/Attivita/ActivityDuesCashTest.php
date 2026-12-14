<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\DuesCollection;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

/*
 * Cassa della segreteria dal dovuto per corsi, eventi e prenotazioni alle date (ActivityDues::line/attach), con lo sconto:
 * la voce conta come pagata per incassato + sconto, da restituire c'è solo l'incassato. Dati inventati.
 */

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $this->org = $this->createOrg('Polisportiva Alfa');
    $this->orgContext()->enter($this->org->id);
    $this->cash = Account::query()->sole()->id;
    $this->fee = (string) app(Ledger::class)->categoryFor(CategoryKind::ActivityFee);
    $this->anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
    $this->gino = Person::create(['first_name' => 'Gino', 'last_name' => 'Bianchi'])->id;
});

it('incassa un mese di corso dalla cassa con lo sconto: saldato, come collect(), e da restituire solo l\'incassato', function (): void {
    $s = app(ActivityService::class);
    $yoga = $s->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => '2027', 'billing' => 'monthly', 'fee_cents' => 3000, 'guest_fee_cents' => 4000]);
    $s->enroll($yoga->id, $this->anna, '2027-01');
    $s->enroll($yoga->id, $this->gino, '2027-01');
    $key = "m:{$yoga->id}:{$this->anna}:2027-01";

    expect(app(ActivityDues::class)->line($key, 2000, 1000, 'open day', '2027-02-10'))->toBe([
        'category_id' => $this->fee, 'person_id' => $this->anna, 'activity_id' => $yoga->id, 'competence_month' => '2027-01', 'description' => 'Contributo Yoga gennaio 2027', 'vat_rate' => null,
    ])
        ->and(fn () => app(ActivityDues::class)->line($key, 2500, 501, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Per gennaio 2027 mancano 30,00 €: l\'importo è troppo alto.')
        ->and(fn () => app(ActivityDues::class)->line("m:{$yoga->id}:{$this->anna}:1999-01", 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'fuori dall\'anno')
        ->and(fn () => app(ActivityDues::class)->line("e:{$yoga->id}:{$this->anna}", 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Voce non valida.');

    $r = app(DuesCollection::class)->collect([['key' => $key, 'cents' => 2000, 'discount_cents' => 1000, 'note' => 'open day']], $this->cash, '2027-02-10', null, $this->anna);
    $s->collect($yoga->id, $this->gino, $this->cash, '2027-02-10', ['2027-01']);

    $mine = Transaction::query()->findOrFail($r['transactions'][0]);
    $desk = Transaction::query()->where('person_id', $this->gino)->sole();
    $status = collect($s->status($yoga))->keyBy('person_id');
    expect($mine->category_id)->toBe($desk->category_id)->and($mine->activity_id)->toBe($desk->activity_id)
        ->and($mine->competence_month)->toBe($desk->competence_month)
        ->and($mine->description)->toBe($desk->description.' · sconto 10,00 € (open day)')
        ->and($mine->amount_cents)->toBe(2000)->and($mine->discount_cents)->toBe(1000)
        ->and(collect($status[$this->anna]['summary']['months'])->firstWhere('month', '2027-01')['missing'])->toBe(0)
        ->and(collect(app(ActivityDues::class)->dues([$this->anna]))->pluck('key')->all())->not->toContain($key)
        ->and(fn () => $s->collect($yoga->id, $this->anna, $this->cash, '2027-02-10', ['2027-01'], 100))->toThrow(ActivityError::class, 'già pagato')
        // Da restituire c'è solo quanto è entrato davvero.
        ->and(collect(app(Ledger::class)->activityIncomes($yoga->id, $this->anna))->sum('cents'))->toBe(2000);
});

it('incassa il contributo unico di un evento dalla cassa con lo sconto', function (): void {
    $s = app(ActivityService::class);
    $event = $s->save(null, ['name' => 'Cena sociale', 'kind' => 'event', 'social_year' => '2027', 'fee_cents' => 2500, 'starts_on' => '2027-02-20']);
    $s->enroll($event->id, $this->anna);
    $key = "e:{$event->id}:{$this->anna}";

    expect(app(ActivityDues::class)->line($key, 2000, 500, '', '2027-02-10'))->toMatchArray(['person_id' => $this->anna, 'activity_id' => $event->id, 'description' => 'Contributo Cena sociale'])
        ->and(fn () => app(ActivityDues::class)->line($key, 2000, 501, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'supera quanto manca');

    app(DuesCollection::class)->collect([['key' => $key, 'cents' => 2000, 'discount_cents' => 500]], $this->cash, '2027-02-10', null, $this->anna);
    expect($s->status($event)[0]['summary']['regular'])->toBeTrue()
        ->and(app(ActivityDues::class)->dues([$this->anna]))->toBe([])
        ->and(fn () => app(ActivityDues::class)->line($key, 1, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'già pagata');
});

it('incassa una prenotazione a una data dalla cassa con lo sconto e la collega; il rimborso resta l\'incassato', function (): void {
    $sessions = app(SessionService::class);
    $a = app(ActivityService::class)->save(null, ['name' => 'Escursioni', 'kind' => 'recurring', 'social_year' => '2027', 'fee_cents' => 3000, 'guest_fee_cents' => 4000]);
    $sessions->addDates($a->id, '2027-02-12', null, false, '09:00', '13:00', 'Rifugio', 10);
    $date = $sessions->sessions($a)[0]['id'];
    $mine = $sessions->book($date, $this->anna);
    $desk = $sessions->book($date, $this->gino);
    $key = 'b:'.$mine->id;

    expect(app(ActivityDues::class)->line($key, 2000, 1000, '', '2027-02-10'))->toBe([
        'category_id' => $this->fee, 'person_id' => $this->anna, 'activity_id' => $a->id, 'competence_month' => '2027-02', 'description' => 'Contributo Escursioni 12/02/2027', 'vat_rate' => null,
    ])
        ->and(fn () => app(ActivityDues::class)->line($key, 2000, 1001, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'L\'importo supera quanto manca da incassare (30,00 €).');

    $r = app(DuesCollection::class)->collect([['key' => $key, 'cents' => 2000, 'discount_cents' => 1000]], $this->cash, '2027-02-10', null, $this->anna);
    $sessions->collect($desk->id, $this->cash, '2027-02-10', null, null);

    $tx = Transaction::query()->findOrFail($r['transactions'][0]);
    $other = Transaction::query()->where('person_id', $this->gino)->sole();
    expect(DB::table('app.booking_payments')->where('booking_id', $mine->id)->pluck('transaction_id')->all())->toBe([$tx->id])
        ->and([$tx->category_id, $tx->activity_id, $tx->competence_month])->toBe([$other->category_id, $other->activity_id, $other->competence_month])
        ->and($tx->description)->toBe($other->description.' · sconto 10,00 €')
        ->and($sessions->settled([$mine->id]))->toBe([$mine->id => 3000])
        ->and($sessions->paid([$mine->id]))->toBe([$mine->id => 2000])
        ->and(collect($sessions->bookings($date))->firstWhere('person_id', $this->anna))->toMatchArray(['state' => 'paid'])
        ->and(app(ActivityDues::class)->dues([$this->anna]))->toBe([])
        ->and(fn () => $sessions->collect($mine->id, $this->cash, '2027-02-10', 100, null))->toThrow(ActivityError::class, 'già pagata')
        ->and(fn () => app(ActivityDues::class)->attach('b:boh', $tx->id, '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Voce non valida.');
});
