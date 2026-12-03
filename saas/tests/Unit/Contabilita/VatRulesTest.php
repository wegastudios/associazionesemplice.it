<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\VatRules;

// Regole della liquidazione IVA (DPR 100/98, DPR 542/99, DL 16/2012): da far controllare ai consulenti prima di accendere.

it('mensile: dodici periodi, scadenza il 16 del mese dopo, spostata per sabati, festivi e agosto', function (): void {
    $p = VatRules::periods(2027, VatRules::MONTHLY);
    expect($p)->toHaveCount(12)
        ->and($p[0])->toBe(['key' => '2027-01', 'label' => 'Gennaio 2027', 'from' => '2027-01-01', 'to' => '2027-01-31', 'due' => '2027-02-16', 'quarter' => null])
        ->and($p[1]['to'])->toBe('2027-02-28')
        ->and($p[3]['due'])->toBe('2027-05-17')   // 16 maggio 2027 è domenica
        ->and($p[6]['due'])->toBe('2027-08-20')   // proroga di agosto
        ->and($p[11]['due'])->toBe('2028-01-17'); // 16 gennaio 2028 è domenica
});

it('trimestrale: quattro periodi, il quarto entro il 16 marzo dell\'anno dopo', function (): void {
    expect(array_column(VatRules::periods(2027, VatRules::QUARTERLY), 'due', 'key'))->toBe([
        '2027-T1' => '2027-05-17', '2027-T2' => '2027-08-20', '2027-T3' => '2027-11-16', '2027-T4' => '2028-03-16',
    ])->and(VatRules::periods(2027, VatRules::QUARTERLY)[2])->toMatchArray(['from' => '2027-07-01', 'to' => '2027-09-30', 'quarter' => 3]);
});

it('festività: Pasqua e Pasquetta calcolate, feste fisse', function (): void {
    expect(VatRules::easter(2026)->format('Y-m-d'))->toBe('2026-04-05')
        ->and(VatRules::easter(2027)->format('Y-m-d'))->toBe('2027-03-28')
        ->and(VatRules::easter(2025)->format('Y-m-d'))->toBe('2025-04-20')
        ->and(VatRules::holiday(new DateTimeImmutable('2027-03-29')))->toBeTrue()
        ->and(VatRules::holiday(new DateTimeImmutable('2027-06-02')))->toBeTrue()
        ->and(VatRules::holiday(new DateTimeImmutable('2027-06-03')))->toBeFalse()
        ->and(VatRules::dueDate('2027-01-16'))->toBe('2027-01-18')
        ->and(VatRules::dueDate('2026-04-25'))->toBe('2026-04-27');
});

it('riepilogo del periodo: saldo a debito indicativo e credito al periodo dopo, senza rinvii né interessi', function (): void {
    expect(VatRules::settle(221000, 110000, 0, VatRules::MONTHLY))->toBe(['debit' => 221000, 'credit' => 110000, 'carried_in' => 0, 'balance' => 111000, 'interest' => 0, 'payable' => 111000, 'carried_out' => 0])
        // Sotto i 100 € niente rinvio: il saldo resta, il commercialista decide.
        ->and(VatRules::settle(15000, 10000, 0, VatRules::MONTHLY))->toMatchArray(['payable' => 5000, 'carried_out' => 0])
        ->and(VatRules::settle(15000, 0, 5000, VatRules::MONTHLY)['payable'])->toBe(10000)
        // Un debito rinviato da una liquidazione chiusa prima della regola nuova si somma ancora.
        ->and(VatRules::settle(20000, 0, -5000, VatRules::MONTHLY))->toMatchArray(['balance' => 25000, 'payable' => 25000, 'carried_out' => 0])
        ->and(VatRules::settle(0, 30000, 10000, VatRules::MONTHLY))->toMatchArray(['balance' => -40000, 'payable' => 0, 'carried_out' => 40000]);
});

it('trimestrale: niente interessi dell\'1% (li calcola il commercialista)', function (): void {
    expect(VatRules::settle(100000, 0, 0, VatRules::QUARTERLY))->toMatchArray(['interest' => 0, 'payable' => 100000])
        ->and(VatRules::settle(5000, 8000, 0, VatRules::QUARTERLY))->toMatchArray(['interest' => 0, 'payable' => 0, 'carried_out' => 3000])
        ->and(VatRules::regimeLabels()[VatRules::QUARTERLY])->toBe('Trimestrale');
});

it('scorporo dell\'IVA da un importo IVA compresa; esente e fuori campo senza IVA', function (): void {
    expect(VatRules::split(1220000, 22))->toBe(['taxable' => 1000000, 'vat' => 220000])
        ->and(VatRules::split(5500, 10))->toBe(['taxable' => 5000, 'vat' => 500])
        ->and(VatRules::split(5000, 0))->toBe(['taxable' => 5000, 'vat' => 0])
        ->and(VatRules::split(5000, null))->toBe(['taxable' => 5000, 'vat' => 0])
        ->and(VatRules::validPeriod('2027-T2', 2027, VatRules::QUARTERLY))->toBeTrue()
        ->and(VatRules::validPeriod('2027-T2', 2027, VatRules::MONTHLY))->toBeFalse()
        ->and(VatRules::validPeriod('2026-05', 2027, VatRules::MONTHLY))->toBeFalse();
});

it('IVA detraibile: percentuale della spesa promiscua, poi pro-rata dell\'anno, arrotondando al centesimo', function (): void {
    expect(VatRules::deductible(22000, null, null))->toBe(22000)
        ->and(VatRules::deductible(22000, 6000, null))->toBe(13200)
        ->and(VatRules::deductible(22000, 6000, 5000))->toBe(6600)
        ->and(VatRules::deductible(22000, null, 3333))->toBe(7333)
        ->and(VatRules::deductible(22000, 0, null))->toBe(0);
});
