<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\DuesCollection;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Payments\MembershipDues;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;

/*
 * Cassa della segreteria dal dovuto per la quota associativa (MembershipDues::line/attach), con lo sconto: la tessera
 * dell'anno nasce legata al movimento, come renewWithPayment(), senza un secondo movimento. Dati inventati.
 */

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $this->org = $this->createOrg('Circolo Delta');
    $this->orgContext()->enter($this->org->id);
    app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 4000);
    $this->cash = Account::query()->sole()->id;
    $this->anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
});

it('incassa la quota dalla cassa con lo sconto e crea la tessera legata al movimento', function (): void {
    $memberships = app(MembershipService::class);
    $dues = app(MembershipDues::class);
    $year = $memberships->renewalPlan($this->anna)['year'];
    $key = "q:{$this->anna}:{$year}";
    expect(collect($dues->dues([$this->anna]))->pluck('key')->all())->toBe([$key])
        ->and($dues->line($key, 3000, 1000, 'nuovo socio', '2027-02-10'))->toBe([
            'category_id' => app(Ledger::class)->categoryFor(CategoryKind::Membership), 'person_id' => $this->anna, 'activity_id' => null, 'competence_month' => null,
            'description' => 'Quota associativa '.$year,
        ])
        ->and(fn () => $dues->line($key, 3000, 1001, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'L\'importo supera la quota associativa (40,00 €).')
        ->and(fn () => $dues->line("q:{$this->anna}:1999", 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'non è quella da rinnovare')
        ->and(fn () => $dues->line('q:boh', 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Voce non valida.');

    $r = app(DuesCollection::class)->collect([['key' => $key, 'cents' => 3000, 'discount_cents' => 1000, 'note' => 'nuovo socio']], $this->cash, '2027-02-10', null, $this->anna);

    $tx = Transaction::query()->findOrFail($r['transactions'][0]);
    expect(Transaction::query()->count())->toBe(1)
        ->and($tx->description)->toBe('Quota associativa '.$year.' · sconto 10,00 € (nuovo socio)')
        ->and($tx->amount_cents)->toBe(3000)->and($tx->discount_cents)->toBe(1000)
        ->and($memberships->holds($this->anna, $year))->toBeTrue()
        ->and(DB::table('app.memberships')->where('person_id', $this->anna)->whereNull('voided_at')->get(['source', 'transaction_id'])->map(fn (object $m): array => (array) $m)->all())
        ->toBe([['source' => 'payment', 'transaction_id' => $tx->id]])
        ->and($dues->dues([$this->anna]))->toBe([])
        ->and(fn () => $dues->line($key, 100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'ha già la tessera');

    // Stornato l'incasso, la tessera non vale più e la quota torna da pagare.
    app(Ledger::class)->void($tx->id, 'errore');
    expect($memberships->holds($this->anna, $year))->toBeFalse()
        ->and(collect($dues->dues([$this->anna]))->pluck('key')->all())->toBe([$key]);
});
