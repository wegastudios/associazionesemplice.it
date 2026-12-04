<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Soci\Models\Person;

// Rimborsi spese per competenza nella partita doppia (Contabilità avanzata, titolare 4/12/2026). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-20 10:00:00'));
    config(['saas.volunteer_refunds.enabled' => true, 'saas.double_entry.enabled' => true, 'saas.refund_accrual.enabled' => true]);
    $this->org = $this->createOrg('Circolo Omega');
});

/** Un rimborso di 8,00 € per una spesa di dicembre 2026, approvato a dicembre e pagato a gennaio 2027. */
function raRefundPaidNextYear(): void
{
    $refunds = app(VolunteerRefundService::class);
    $person = Person::create(['first_name' => 'Giulia', 'last_name' => 'Neri', 'type' => 'volunteer'])->id;
    $r = $refunds->request($person, RefundRules::SELFCERT, '2026-12-15', 'Cancelleria per la festa', '8,00', null, null);
    $refunds->approve($r['id'], null);
    app(FiscalYearService::class)->yearFor('2027-01-10');
    test()->travelTo(new DateTimeImmutable('2027-01-10 10:00:00'));
    $refunds->pay($r['id'], Account::query()->where('type', 'cash')->sole()->id, '2027-01-10', null);
}

it('approvato e non pagato a fine anno: costo dell\'anno della spesa e debito; il pagamento dell\'anno dopo chiude il debito', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        raRefundPaidNextYear();
        $de = app(DoubleEntry::class);
        $t2026 = collect($de->trialBalance(2026)['rows'])->keyBy('code');
        $t2027 = collect($de->trialBalance(2027)['rows'])->keyBy('code');
        $cost = ChartRules::defaultFor('member_reimbursement', false);
        expect($t2026[ChartRules::REFUND_DEBT]['credit'])->toBe(800)
            ->and($t2026[$cost]['debit'])->toBe(800)
            ->and($t2027[ChartRules::REFUND_DEBT]['debit'])->toBe(800)
            ->and($t2027->has($cost))->toBeFalse();
    });
});

it('spenta: il rimborso è un costo dell\'anno in cui si paga, come prima', function (): void {
    config(['saas.refund_accrual.enabled' => false]);
    $this->orgContext()->run($this->org->id, function (): void {
        raRefundPaidNextYear();
        $de = app(DoubleEntry::class);
        $cost = ChartRules::defaultFor('member_reimbursement', false);
        expect(collect($de->trialBalance(2026)['rows'])->keyBy('code')->has(ChartRules::REFUND_DEBT))->toBeFalse()
            ->and(collect($de->trialBalance(2027)['rows'])->keyBy('code')[$cost]['debit'])->toBe(800);
    });
});
