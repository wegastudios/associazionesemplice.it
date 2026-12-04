<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\MemberReceivables;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\Soci\Services\SuspensionService;
use Illuminate\Support\Facades\DB;

// Sospensione dei soci (S1 e S2 del titolare, 4/12/2026; docs/SOCI_SOSPENSIONE.md). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00'));
    config(['saas.member_suspension.enabled' => true, 'saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('Circolo Sigma');
});

function suCash(): string
{
    return Account::query()->where('type', 'cash')->sole()->id;
}

function suPerson(string $first): string
{
    return Person::create(['first_name' => $first, 'last_name' => 'Verdi', 'type' => 'ordinary'])->id;
}

function suSuspended(string $id): bool
{
    return Person::query()->whereKey($id)->whereNotNull('suspended_at')->exists();
}

it('un anno in attesa senza presenze sospende, con presenze aspetta; al secondo anno il credito diventa una perdita', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 4000);
        $ms = app(MembershipService::class);
        $fy = app(FiscalYearService::class);
        $ids = [];
        foreach (['anna', 'bruno', 'carla', 'dario'] as $who) {
            $ids[$who] = suPerson(ucfirst($who));
            $ms->renewWithPayment($ids[$who], suCash(), 4000, '2026-03-01', '2026', PaymentMethod::Cash);
        }
        $nuovo = suPerson('Nuovo'); // mai tesserato: non si tocca

        // 2027: Dario rinnova; Bruno viene a lezione senza tessera; Carla è segnata assente.
        $fy->yearFor('2027-02-01');
        $this->travelTo(new DateTimeImmutable('2027-02-01 10:00:00'));
        $ms->renewWithPayment($ids['dario'], suCash(), 4000, '2027-02-01', '2027', PaymentMethod::Cash);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => '2027',
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1]]);
        foreach (['bruno' => true, 'carla' => false] as $who => $present) {
            DB::table('app.attendance')->insert(['org_id' => $this->org->id, 'activity_id' => $yoga->id, 'lesson_date' => '2027-11-08', 'person_id' => $ids[$who], 'present' => $present]);
        }
        // Fine 2027: il credito della quota di Bruno.
        $this->travelTo(new DateTimeImmutable('2027-12-20 10:00:00'));
        expect(app(MemberReceivables::class)->book(2027, 'RG.A.R1', [$ids['bruno'] => 4000]))->toBe(1);

        // 2 gennaio 2028: il 2027 è finito.
        $fy->yearFor('2028-01-02');
        $this->travelTo(new DateTimeImmutable('2028-01-02 06:00:00'));
        $su = app(SuspensionService::class);
        expect($su->autoSuspend())->toBe(2)
            ->and(suSuspended($ids['anna']))->toBeTrue()
            ->and(suSuspended($ids['carla']))->toBeTrue()
            ->and(suSuspended($ids['bruno']))->toBeFalse()
            ->and(suSuspended($ids['dario']))->toBeFalse()
            ->and(suSuspended($nuovo))->toBeFalse()
            ->and(Person::query()->findOrFail($ids['anna'])->suspended_at?->setTimezone('Europe/Rome')->format('Y-m-d'))->toBe('2027-12-31')
            ->and($su->autoSuspend())->toBe(0)
            ->and(fn () => $ms->renewWithPayment($ids['anna'], suCash(), 4000, '2028-01-02', '2028', PaymentMethod::Cash))->toThrow(PeopleError::class, 'sospeso');

        // 2 gennaio 2029: Bruno non ha pagato il 2027 (sospeso, credito perso); Dario non ha rinnovato il 2028 (sospeso).
        $fy->yearFor('2029-01-02');
        $this->travelTo(new DateTimeImmutable('2029-01-02 06:00:00'));
        expect($su->autoSuspend())->toBe(2)
            ->and(suSuspended($ids['bruno']))->toBeTrue()
            ->and(suSuspended($ids['dario']))->toBeTrue();
        $de = app(DoubleEntry::class);
        $t = collect($de->trialBalance(2028)['rows'])->keyBy('code');
        expect($t['RG.A.C7']['debit'])->toBe(4000)
            ->and($t['SP.C.II.2']['credit'])->toBe(4000)
            ->and(app(MemberReceivables::class)->rows(2027)[0]['lost'])->toBeTrue();

        // Bruno riattivato paga la quota 2027: sopravvenienza attiva, non ricavo delle quote.
        $su->reactivate($ids['bruno']);
        $this->travelTo(new DateTimeImmutable('2029-01-10 10:00:00'));
        $ms->renewWithPayment($ids['bruno'], suCash(), 4000, '2029-01-10', '2027', PaymentMethod::Cash);
        $t = collect($de->trialBalance(2029)['rows'])->keyBy('code');
        expect($t['RG.A.R10']['credit'])->toBe(4000)
            ->and($t->has('RG.A.R1'))->toBeFalse()
            ->and(app(MemberReceivables::class)->rows(2027)[0]['paid'])->toBeTrue();
    });
});

it('a mano: sospendi e riattiva dalla scheda; con l\'interruttore spento non c\'è niente', function (): void {
    $op = $this->createUser('segreteria@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $id = $this->orgContext()->run($this->org->id, fn (): string => suPerson('Elena'));

    $this->actingAs($op)->post('/gestionale/soci/'.$id.'/sospendi')->assertSessionHas('status');
    expect($this->orgContext()->run($this->org->id, fn (): bool => suSuspended($id)))->toBeTrue();
    $this->actingAs($op)->post('/gestionale/soci/'.$id.'/riattiva')->assertSessionHas('status', 'Socio riattivato.');
    expect($this->orgContext()->run($this->org->id, fn (): bool => suSuspended($id)))->toBeFalse();

    config(['saas.member_suspension.enabled' => false]);
    $this->actingAs($op)->post('/gestionale/soci/'.$id.'/sospendi')->assertNotFound();
    $this->orgContext()->run($this->org->id, function () use ($id): void {
        Person::query()->whereKey($id)->update(['suspended_at' => now()]);
        expect(app(SuspensionService::class)->isSuspended($id))->toBeFalse()
            ->and(app(SuspensionService::class)->autoSuspend())->toBe(0);
    });
});
