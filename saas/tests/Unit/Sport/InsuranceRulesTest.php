<?php

declare(strict_types=1);

use App\Modules\Sport\Rules\InsuranceRules as I;

// Casi portati da InsuranceTest del plugin.

/** @return array{valid_from: string, valid_to: string} */
function policyDates(string $from, string $to): array
{
    return ['valid_from' => $from, 'valid_to' => $to];
}

it('senza polizza: nessuna copertura', function (): void {
    expect(I::statusOf(null, '2026-10-06'))->toBe(I::NONE);
});

it('una polizza in corso è in regola', function (): void {
    expect(I::statusOf(policyDates('2026-01-01', '2026-12-31'), '2026-10-06'))->toBe(I::VALID);
});

it('in scadenza negli ultimi trenta giorni', function (): void {
    expect(I::statusOf(policyDates('2026-01-01', '2026-10-30'), '2026-10-06'))->toBe(I::EXPIRING)
        ->and(I::statusOf(policyDates('2026-01-01', '2026-11-05'), '2026-10-06'))->toBe(I::EXPIRING)
        ->and(I::statusOf(policyDates('2026-01-01', '2026-11-06'), '2026-10-06'))->toBe(I::VALID);
});

it('l\'ultimo giorno è ancora coperto', function (): void {
    expect(I::statusOf(policyDates('2026-01-01', '2026-10-06'), '2026-10-06'))->toBe(I::EXPIRING);
});

it('una polizza finita è scaduta', function (): void {
    expect(I::statusOf(policyDates('2025-01-01', '2025-12-31'), '2026-10-06'))->toBe(I::EXPIRED);
});

it('una copertura non ancora iniziata vale come nessuna', function (): void {
    expect(I::statusOf(policyDates('2027-01-01', '2027-12-31'), '2026-10-06'))->toBe(I::NONE);
});
