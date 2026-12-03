<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\L398Rules;

// Regole della L. 398/1991: da far controllare ai consulenti prima di accendere.

it('tipi di provento senza percentuali di detrazione: la detrazione la calcola il commercialista', function (): void {
    expect(L398Rules::isKind('general'))->toBeTrue()
        ->and(L398Rules::isKind('broadcast'))->toBeTrue()
        ->and(L398Rules::isKind('altro'))->toBeFalse()
        ->and(L398Rules::kindLabels())->toBe(['general' => 'Provento commerciale', 'sponsorship' => 'Sponsorizzazione', 'broadcast' => 'Diritti radio-TV']);
});

it('trimestri: versamento entro il 16 del secondo mese dopo, il quarto a febbraio', function (): void {
    expect(array_column(L398Rules::quarters(2027), 'due', 'quarter'))->toBe([1 => '2027-05-17', 2 => '2027-08-20', 3 => '2027-11-16', 4 => '2028-02-16'])
        ->and(L398Rules::quarters(2027)[3])->toMatchArray(['from' => '2027-10-01', 'to' => '2027-12-31']);
});

it('contatore dei 400.000 euro: avviso chiudibile dai 300.000, fisso dai 380.000, oltre il limite il regime cessa dal mese dopo', function (): void {
    expect(L398Rules::counter(29_999_999))->toBe(L398Rules::OK)
        ->and(L398Rules::counter(30_000_000))->toBe(L398Rules::NEAR)
        ->and(L398Rules::counter(37_999_999))->toBe(L398Rules::NEAR)
        ->and(L398Rules::counter(38_000_000))->toBe(L398Rules::CLOSE)
        ->and(L398Rules::counter(40_000_000))->toBe(L398Rules::CLOSE)
        ->and(L398Rules::counter(40_000_001))->toBe(L398Rules::OVER)
        ->and(L398Rules::dismissible(L398Rules::NEAR))->toBeTrue()
        ->and(L398Rules::dismissible(L398Rules::CLOSE))->toBeFalse()
        ->and(L398Rules::dismissible(L398Rules::OVER))->toBeFalse()
        ->and(L398Rules::endsFrom('2027-12'))->toBe('2028-01')
        ->and(L398Rules::endsFrom('2027-03'))->toBe('2027-04');
});
