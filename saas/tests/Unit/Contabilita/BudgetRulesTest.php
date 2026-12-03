<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\BudgetRules;

// Regole pure del bilancio preventivo, con gli stessi numeri delle prove del plugin (BlockDRulesTest, «Preventivo»).

it('confronta una spesa: quanto resta, percentuale, quasi esaurita, oltre', function (): void {
    $c = BudgetRules::compare(BudgetRules::EXPENSE, 100000, 40000);
    $over = BudgetRules::compare(BudgetRules::EXPENSE, 1000, 1200);
    expect($c)->toBe(['diff' => 60000, 'percent' => 40, 'status' => BudgetRules::OK])
        ->and(BudgetRules::compare(BudgetRules::EXPENSE, 1000, 950)['status'])->toBe(BudgetRules::NEAR)
        ->and($over['status'])->toBe(BudgetRules::OVER)
        ->and($over['diff'])->toBe(-200);
});

it('confronta un\'entrata, una voce non prevista e una vuota', function (): void {
    $none = BudgetRules::compare(BudgetRules::INCOME, 0, 0);
    expect(BudgetRules::compare(BudgetRules::INCOME, 5000, 6000))->toBe(['diff' => 1000, 'percent' => 120, 'status' => BudgetRules::OK])
        ->and(BudgetRules::compare(BudgetRules::EXPENSE, 0, 300)['status'])->toBe(BudgetRules::UNPLANNED)
        ->and($none['status'])->toBe(BudgetRules::NONE)
        ->and($none['percent'])->toBeNull();
});

it('unisce il consuntivo: le voci con movimenti compaiono anche se non previste', function (): void {
    $rows = BudgetRules::merge([['category_id' => 'a', 'type' => 'expense', 'planned' => 1000]], ['a' => 400, 'b' => 250, 'c' => 0], ['a' => 'expense', 'b' => 'income', 'c' => 'expense']);
    $t = BudgetRules::totals($rows);
    expect($rows)->toHaveCount(2)
        ->and($rows[0]['planned'])->toBe(1000)
        ->and($rows[1]['status'])->toBe(BudgetRules::UNPLANNED)
        ->and($t)->toBe(['income_planned' => 0, 'income_actual' => 250, 'expense_planned' => 1000, 'expense_actual' => 400, 'result_planned' => -1000, 'result_actual' => -150]);
});

it('scala gli importi, controlla l\'anno e riconosce le nature delle voci', function (): void {
    expect(BudgetRules::scale(10000, 10))->toBe(11000)
        ->and(BudgetRules::scale(10000, -10))->toBe(9000)
        ->and(BudgetRules::scale(10000, -100))->toBe(0)
        ->and(BudgetRules::scale(10000, -500))->toBe(0)
        ->and(BudgetRules::scale(100, 5000))->toBe(1100)
        ->and(BudgetRules::validYear(2026))->toBeTrue()
        ->and(BudgetRules::validYear(1800))->toBeFalse()
        ->and(BudgetRules::typeOfKind('donation'))->toBe(BudgetRules::INCOME)
        ->and(BudgetRules::typeOfKind('general_cost'))->toBe(BudgetRules::EXPENSE)
        ->and(BudgetRules::typeOfKind('adjustment'))->toBeNull()
        ->and(BudgetRules::typeOfKind('altro'))->toBeNull();
});
