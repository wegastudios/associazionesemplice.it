<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\ManualEntries;
use App\Modules\Contabilita\Advanced\MemberReceivables;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Quote dei soci ancora da incassare (F, risposte del titolare del 4/12/2026). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-12-20 10:00:00'));
    config(['saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('Circolo Tau');
});

/**
 * Anna (presente, senza tessera 2027), Bruno (presente, tessera 2027 pagata), Carla (assente a lezione).
 *
 * @return array{anna: string, bruno: string, carla: string}
 */
function mrPeople(string $orgId): array
{
    app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 4000);
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
        'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1]]);
    $p = static fn (string $first): string => Person::create(['first_name' => $first, 'last_name' => 'Rossi', 'type' => 'ordinary'])->id;
    $ids = ['anna' => $p('Anna'), 'bruno' => $p('Bruno'), 'carla' => $p('Carla')];
    app(MembershipService::class)->renewWithPayment($ids['bruno'], $cash, 4000, '2027-02-01', '2027', PaymentMethod::Cash);
    foreach (['anna' => true, 'bruno' => true, 'carla' => false] as $who => $present) {
        DB::table('app.attendance')->insert(['org_id' => $orgId, 'activity_id' => $yoga->id, 'lesson_date' => '2027-11-08', 'person_id' => $ids[$who], 'present' => $present]);
    }

    return $ids;
}

it('in elenco solo i soci con presenze e senza tessera; il credito non si storna e lo chiude l\'incasso della tessera', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $ids = mrPeople($this->org->id);
        $mr = app(MemberReceivables::class);
        $de = app(DoubleEntry::class);

        expect($mr->label(2027))->toBe('2027')
            ->and($mr->candidates(2027))->toBe([['person_id' => $ids['anna'], 'name' => 'Rossi Anna', 'cents' => 4000]])
            ->and(fn () => $mr->book(2027, 'RG.A.R1', [$ids['carla'] => 4000]))->toThrow(LedgerError::class, 'non è nell\'elenco')
            ->and(fn () => $mr->book(2027, 'SP.C.II.2', [$ids['anna'] => 4000]))->toThrow(LedgerError::class, 'conto di ricavo');

        expect($mr->book(2027, 'RG.A.R1', [$ids['anna'] => 4000]))->toBe(1)
            ->and($mr->candidates(2027))->toBe([])
            ->and($mr->rows(2027))->toHaveCount(1)
            ->and($mr->rows(2027)[0]['paid'])->toBeFalse()
            ->and(fn () => app(ManualEntries::class)->addMemberReceivable(2027, 'Doppia', 'RG.A.R1', 4000, $ids['anna'], 'Rossi Anna'))->toThrow(LedgerError::class, 'già tra i crediti');
        $t = collect($de->trialBalance(2027)['rows'])->keyBy('code');
        expect($t['SP.C.II.2']['debit'])->toBe(4000)->and($t['RG.A.R1']['credit'])->toBe(8000);

        // Gennaio: Anna paga la tessera 2027; l'incasso chiude il credito e non è un ricavo del 2028.
        app(FiscalYearService::class)->yearFor('2028-01-10');
        $this->travelTo(new DateTimeImmutable('2028-01-10 10:00:00'));
        app(MembershipService::class)->renewWithPayment($ids['anna'], Account::query()->where('type', 'cash')->sole()->id, 4000, '2028-01-10', '2027', PaymentMethod::Cash);
        $t = collect($de->trialBalance(2028)['rows'])->keyBy('code');
        expect($mr->rows(2027)[0]['paid'])->toBeTrue()
            ->and($t['SP.C.II.2']['credit'])->toBe(4000)
            ->and($t->has('RG.A.R1'))->toBeFalse()
            ->and(array_filter($de->journal(2028), static fn (array $e): bool => str_starts_with($e['description'], 'Storno')))->toBe([]);
    });
});

it('la pagina mostra l\'elenco e registra le quote scelte', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $ids = $this->orgContext()->run($this->org->id, fn (): array => mrPeople($this->org->id));
    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('dues.label', '2027')->where('dues.code', 'RG.A.R1')
            ->where('dues.candidates.0.person_id', $ids['anna'])->where('dues.candidates.0.amount', '40,00'));
    $this->actingAs($op)->post('/gestionale/partita-doppia/2027/quote-da-incassare', ['code' => 'RG.A.R1', 'rows' => [['person_id' => $ids['anna'], 'amount' => '35,00']]])
        ->assertSessionHas('success', 'Registrata la quota da incassare.');
    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')
        ->assertInertia(fn (Assert $page) => $page->where('dues.candidates', [])->where('dues.rows.0.amount', '35,00 €')->where('dues.rows.0.paid', false));
});
