<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\L398Rules;

// Regole della L. 398/1991: da far controllare ai consulenti prima di accendere.

it('detrazione forfettaria per tipo di provento', function (): void {
    expect(L398Rules::deduction(11000, L398Rules::GENERAL))->toBe(5500)
        ->and(L398Rules::deduction(11000, L398Rules::SPONSORSHIP))->toBe(5500)
        ->and(L398Rules::deduction(11000, L398Rules::BROADCAST))->toBe(3667)
        ->and(L398Rules::deduction(-11000, L398Rules::GENERAL))->toBe(-5500)
        ->and(L398Rules::isKind('general'))->toBeTrue()
        ->and(L398Rules::isKind('altro'))->toBeFalse();
});

it('trimestri: versamento entro il 16 del secondo mese dopo, il quarto a febbraio', function (): void {
    expect(array_column(L398Rules::quarters(2027), 'due', 'quarter'))->toBe([1 => '2027-05-17', 2 => '2027-08-20', 3 => '2027-11-16', 4 => '2028-02-16'])
        ->and(L398Rules::quarters(2027)[3])->toMatchArray(['from' => '2027-10-01', 'to' => '2027-12-31']);
});

it('contatore dei 400.000 euro: avviso dal 90%, oltre il limite il regime cessa dal mese dopo', function (): void {
    expect(L398Rules::counter(35_999_999))->toBe(L398Rules::OK)
        ->and(L398Rules::counter(36_000_000))->toBe(L398Rules::NEAR)
        ->and(L398Rules::counter(40_000_000))->toBe(L398Rules::NEAR)
        ->and(L398Rules::counter(40_000_001))->toBe(L398Rules::OVER)
        ->and(L398Rules::endsFrom('2027-12'))->toBe('2028-01')
        ->and(L398Rules::endsFrom('2027-03'))->toBe('2027-04');
});

it('reddito: 3% dei proventi più le plusvalenze', function (): void {
    expect(L398Rules::income(135000, 0))->toBe(4050)
        ->and(L398Rules::income(135000, 20000))->toBe(24050)
        ->and(L398Rules::income(-5000, 0))->toBe(0);
});
