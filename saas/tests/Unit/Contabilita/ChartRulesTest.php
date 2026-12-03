<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\ChartRules;

// Piano dei conti della partita doppia (schemi del D.M. 5/3/2020).

it('codici unici, natura nota, sezione nota, costanti nel piano', function (): void {
    $codes = array_column(ChartRules::base(), 'code');
    expect(count($codes))->toBe(count(array_unique($codes)));
    foreach (ChartRules::base() as $a) {
        expect(ChartRules::NATURE_LABELS)->toHaveKey($a['nature'])
            ->and(ChartRules::SECTIONS)->toHaveKey($a['section'])
            ->and(str_starts_with($a['code'], $a['section']))->toBeTrue();
    }
    foreach ([ChartRules::CASH, ChartRules::BANK, ChartRules::VAT_CREDIT, ChartRules::VAT_DEBT, ChartRules::FUNDS, ChartRules::ACCRUALS, ChartRules::OPENING, ChartRules::RESULT] as $code) {
        expect(ChartRules::exists($code))->toBeTrue();
    }
});

it('sottoconti: conto di base e natura dal padre', function (): void {
    expect(ChartRules::baseOf('SP.C.IV.1.2'))->toBe('SP.C.IV.1')
        ->and(ChartRules::baseOf('SP.C.IV.1'))->toBe('SP.C.IV.1')
        ->and(ChartRules::baseOf('SP.C.IV.9.1'))->toBeNull()
        ->and(ChartRules::baseOf('RG.A.R1.x'))->toBeNull()
        ->and(ChartRules::nature('RG.A.R1.3'))->toBe(ChartRules::REVENUE)
        ->and(ChartRules::isEconomic('RG.E.C2.1'))->toBeTrue()
        ->and(ChartRules::isEconomic(ChartRules::CASH))->toBeFalse();
});

it('conti di partenza delle categorie: sempre conti economici del verso giusto', function (): void {
    foreach (['membership', 'activity_fee', 'donation', 'other_income'] as $kind) {
        expect(ChartRules::nature(ChartRules::defaultFor($kind, true)))->toBe(ChartRules::REVENUE);
    }
    foreach (['member_reimbursement', 'activity_cost', 'general_cost'] as $kind) {
        expect(ChartRules::nature(ChartRules::defaultFor($kind, false)))->toBe(ChartRules::COST);
    }
    expect(ChartRules::defaultFor('adjustment', true))->toBe('RG.A.R10')
        ->and(ChartRules::defaultFor('adjustment', false))->toBe('RG.A.C7')
        ->and(ChartRules::financialFor('cash'))->toBe(ChartRules::CASH)
        ->and(ChartRules::financialFor('pos'))->toBe(ChartRules::BANK);
});

it('saldo con il segno della natura', function (): void {
    expect(ChartRules::balance(ChartRules::CASH, 500, 200))->toBe(300)
        ->and(ChartRules::balance('RG.A.C2', 500, 200))->toBe(300)
        ->and(ChartRules::balance('RG.A.R1', 200, 500))->toBe(300)
        ->and(ChartRules::balance(ChartRules::VAT_DEBT, 100, 300))->toBe(200);
});
