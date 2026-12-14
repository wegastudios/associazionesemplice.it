<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\DuesCollection;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Crediti\Payments\CreditPackDues;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

/*
 * Cassa della segreteria per i pacchetti della moneta interna (CreditPackDues::line/attach): come la vendita in
 * segreteria, le unità intere sul saldo legate al movimento; importo e sconto fanno il prezzo del pacchetto. Dati inventati.
 */

beforeEach(function (): void {
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Gamma');
    $this->orgContext()->enter($this->org->id);
    $this->cash = Account::query()->sole()->id;
    $this->anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi'])->id;
    app(CreditService::class)->savePacks("10 = 10,00\n25 = 22,00");
});

it('vende un pacchetto dalla cassa con lo sconto e mette le unità sul saldo', function (): void {
    $packs = app(CreditPackDues::class);
    $key = "c:{$this->anna}:10";
    expect($packs->line($key, 800, 200, 'promo', '2027-02-10'))->toBe([
        'category_id' => app(Ledger::class)->categoryFor(CategoryKind::OtherIncome), 'person_id' => $this->anna, 'activity_id' => null, 'competence_month' => null,
        'description' => 'Acquisto AssoCrediti: 10',
    ])
        ->and(fn () => $packs->line($key, 1000, 100, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Il pacchetto costa 10,00 €')
        ->and(fn () => $packs->line($key, 900, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Il pacchetto costa 10,00 €')
        ->and(fn () => $packs->line("c:{$this->anna}:11", 1100, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'Scegli uno dei pacchetti in vendita.');

    $r = app(DuesCollection::class)->collect([['key' => $key, 'cents' => 800, 'discount_cents' => 200, 'note' => 'promo']], $this->cash, now()->toDateString(), null, $this->anna);

    $tx = Transaction::query()->findOrFail($r['transactions'][0]);
    expect(app(CreditService::class)->balance($this->anna))->toBe(10)
        ->and(DB::table('app.credit_entries')->where('person_id', $this->anna)->get(['kind', 'ref_type', 'ref_id'])->map(fn (object $e): array => (array) $e)->all())
        ->toBe([['kind' => 'buy', 'ref_type' => 'desk', 'ref_id' => $tx->id]])
        ->and($tx->amount_cents)->toBe(800)->and($tx->discount_cents)->toBe(200);
});

it('i pacchetti dalla cassa sono solo per i soci', function (): void {
    $guest = Person::create(['first_name' => 'Ospite', 'last_name' => 'Prova', 'type' => MemberType::Guest->value, 'phone' => '333 7654321', 'host_person_id' => $this->anna])->id;

    expect(fn () => app(CreditPackDues::class)->line("c:{$guest}:10", 1000, 0, '', '2027-02-10'))->toThrow(InvalidArgumentException::class, 'solo per i soci');
});
