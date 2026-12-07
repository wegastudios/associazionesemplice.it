<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\ManualEntries;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;

// Entrate per competenza nella Contabilità avanzata (4/12/2026): la quota è dell'anno della tessera. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-12-20 10:00:00'));
    config(['saas.double_entry.enabled' => true, 'saas.income_accrual.enabled' => true]);
    $this->org = $this->createOrg('Circolo Lambda');
});

/**
 * Tessera 2028 pagata il 20/12/2027: il mese di competenza e la proposta di risconto del 2027.
 *
 * @return array{0: mixed, 1: list<array<string, mixed>>}
 */
function iaRenewNextYear(): array
{
    app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 4000);
    $id = Person::create(['first_name' => 'Anna', 'last_name' => 'Bianchi', 'type' => 'ordinary'])->id;
    app(MembershipService::class)->renewWithPayment($id, Account::query()->where('type', 'cash')->sole()->id, 4000, '2027-12-20', '2028', PaymentMethod::Cash);
    $month = DB::table('app.transactions')->where('person_id', $id)->value('competence_month');

    return [$month, array_values(array_filter(app(ManualEntries::class)->proposals(2027), static fn (array $p): bool => $p['template'] === 'deferred_income'))];
}

it('la tessera dell\'anno dopo pagata a dicembre è di competenza dell\'anno della tessera: risconto proposto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$month, $deferred] = iaRenewNextYear();
        expect($month)->toBe('2028-01')
            ->and($deferred)->toHaveCount(1)
            ->and($deferred[0]['cents'])->toBe(4000);
    });
});

it('spenta: nessun mese di competenza, nessuna proposta', function (): void {
    config(['saas.income_accrual.enabled' => false]);
    $this->orgContext()->run($this->org->id, function (): void {
        [$month, $deferred] = iaRenewNextYear();
        expect($month)->toBeNull()->and($deferred)->toBe([]);
    });
});
