<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\DuesCollection;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Payments\ReservationDues;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

/*
 * Cassa della segreteria dal dovuto per le prenotazioni delle risorse (ReservationDues::line/attach), con lo sconto: la
 * prenotazione conta come pagata per incassato + sconto, da restituire c'è solo l'incassato. Dati inventati.
 */

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['resources' => ['daily' => ['tier' => 10, 'web' => false]]], null);
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
    $this->orgContext()->enter($this->org->id);
    $this->cash = Account::query()->sole()->id;
    $this->anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
});

it('incassa una prenotazione dalla cassa con lo sconto, la collega e la dà per saldata', function (): void {
    $hall = app(ResourceService::class)->save(null, ['name' => 'Sala feste', 'typology' => 'daily', 'category' => 'room', 'fee_cents' => 20000]);
    $s = app(ReservationService::class);
    $id = $s->book($hall->id, ['person_id' => $this->anna, 'date' => '2027-02-13', 'units' => 1], null)[0];
    $key = 'r:'.$id;
    expect($s->find($id)->fee_due_cents)->toBe(20000)
        ->and(app(ReservationDues::class)->line($key, 15000, 5000, 'socio storico', '2027-02-10'))->toBe([
            'category_id' => app(Ledger::class)->categoryFor(CategoryKind::OtherIncome), 'person_id' => $this->anna, 'activity_id' => null, 'competence_month' => null,
            'description' => 'Sala feste · 13/02/2027', 'vat_rate' => null,
        ])
        ->and(fn () => app(ReservationDues::class)->line($key, 15000, 5001, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'L\'importo supera quanto manca da incassare (200,00 €).')
        ->and(fn () => app(ReservationDues::class)->line('r:boh', 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Voce non valida.');

    $r = app(DuesCollection::class)->collect([['key' => $key, 'cents' => 15000, 'discount_cents' => 5000, 'note' => 'socio storico']], $this->cash, '2027-02-10', null, $this->anna);

    $tx = Transaction::query()->findOrFail($r['transactions'][0]);
    expect(DB::table('app.reservation_payments')->where('reservation_id', $id)->pluck('transaction_id')->all())->toBe([$tx->id])
        ->and($tx->description)->toBe('Sala feste · 13/02/2027 · sconto 50,00 € (socio storico)')
        ->and($tx->person_id)->toBe($this->anna)
        ->and($s->settled([$id]))->toBe([$id => 20000])
        // Da restituire c'è solo quanto è entrato davvero.
        ->and($s->paid([$id]))->toBe([$id => 15000])
        ->and(app(ReservationDues::class)->dues([$this->anna]))->toBe([])
        ->and(fn () => $s->collect($id, $this->cash, '2027-02-10', 100, null))->toThrow(ResourceError::class, 'già pagata')
        ->and(fn () => app(ReservationDues::class)->line($key, 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'già pagata')
        ->and(DB::table('audit.log')->where('action', 'reservation.paid')->count())->toBe(1);
});

it('una prenotazione pagata in parte con lo sconto resta da pagare solo per il resto', function (): void {
    $hall = app(ResourceService::class)->save(null, ['name' => 'Sala feste', 'typology' => 'daily', 'category' => 'room', 'fee_cents' => 20000]);
    $id = app(ReservationService::class)->book($hall->id, ['person_id' => $this->anna, 'date' => '2027-02-13', 'units' => 1], null)[0];

    app(DuesCollection::class)->collect([['key' => 'r:'.$id, 'cents' => 5000, 'discount_cents' => 5000]], $this->cash, '2027-02-10', null, $this->anna);

    expect(app(ReservationDues::class)->dues([$this->anna]))->toHaveCount(1)
        ->and(app(ReservationDues::class)->dues([$this->anna])[0]['amount_cents'])->toBe(10000);
});
