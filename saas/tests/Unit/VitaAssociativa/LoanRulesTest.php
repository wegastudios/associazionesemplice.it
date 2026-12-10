<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Rules\LoanRules;

// Casi portati da BlockBRulesTest del plugin (inventario e prestiti).

it('riconosce il prestito scaduto e i giorni di ritardo', function (): void {
    expect(LoanRules::isOverdue('2026-05-10', null, '2026-05-10'))->toBeFalse()
        ->and(LoanRules::isOverdue('2026-05-10', null, '2026-05-11'))->toBeTrue()
        ->and(LoanRules::isOverdue('2026-05-10', '2026-05-12', '2026-06-01'))->toBeFalse()
        ->and(LoanRules::status('2026-05-10', null, '2026-05-20'))->toBe(LoanRules::OVERDUE)
        ->and(LoanRules::status('2026-05-10', '2026-05-09', '2026-05-20'))->toBe(LoanRules::RETURNED)
        ->and(LoanRules::status('2026-05-10', null, '2026-05-01'))->toBe(LoanRules::OUT)
        ->and(LoanRules::daysLate('2026-05-10', null, '2026-05-20'))->toBe(10)
        ->and(LoanRules::daysLate('2026-05-10', '2026-05-12', '2026-05-20'))->toBe(0);
});

it('controlla date e quantità di un prestito', function (): void {
    expect(LoanRules::checkDates('2026-05-01', '2026-05-01'))->toBeNull()
        ->and(LoanRules::checkDates('2026-05-02', '2026-05-01'))->not->toBeNull()
        ->and(LoanRules::checkDates('2026-02-31', '2026-05-01'))->not->toBeNull()
        ->and(LoanRules::checkReturn('2026-05-02', '2026-05-01'))->not->toBeNull()
        ->and(LoanRules::available(5, 3))->toBe(2)
        ->and(LoanRules::available(1, 4))->toBe(0)
        ->and(LoanRules::checkQuantity(2, 2, 'good'))->toBeNull()
        ->and(LoanRules::checkQuantity(3, 2, 'good'))->toContain('solo 2')
        ->and(LoanRules::checkQuantity(1, 0, 'good'))->toContain('Tutti i pezzi')
        ->and(LoanRules::checkQuantity(1, 1, 'broken'))->toContain('da riparare')
        ->and(LoanRules::checkQuantity(0, 1, 'good'))->not->toBeNull();
});
