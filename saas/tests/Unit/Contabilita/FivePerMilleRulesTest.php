<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\FivePerMilleRules;

// Regole pure del 5 per mille (D.P.C.M. 23 luglio 2020, art. 16): scadenze, stato, soglia, messaggio.

it('calcola le scadenze: un anno, poi 30 giorni per trasmettere e 30 per pubblicare', function (): void {
    expect(FivePerMilleRules::dueDate('2026-03-10'))->toBe('2027-03-10')
        ->and(FivePerMilleRules::sendDate('2026-03-10'))->toBe('2027-04-09')
        ->and(FivePerMilleRules::publishDate('2026-03-10'))->toBe('2027-05-09');
});

it('trasmette solo da 20.000 euro', function (): void {
    expect(FivePerMilleRules::mustSend(1_999_999))->toBeFalse()
        ->and(FivePerMilleRules::mustSend(2_000_000))->toBeTrue();
});

it('dà lo stato del rendiconto', function (): void {
    $row = ['received_on' => '2026-03-10', 'reported_on' => null, 'amount_cents' => 50000];
    expect(FivePerMilleRules::status($row, '2026-06-01'))->toBe(FivePerMilleRules::OPEN)
        ->and(FivePerMilleRules::status($row, '2027-01-15'))->toBe(FivePerMilleRules::DUE_SOON)
        ->and(FivePerMilleRules::status($row, '2027-03-10'))->toBe(FivePerMilleRules::DUE_SOON)
        ->and(FivePerMilleRules::status($row, '2027-03-11'))->toBe(FivePerMilleRules::OVERDUE)
        ->and(FivePerMilleRules::status(['reported_on' => '2026-12-01'] + $row, '2028-01-01'))->toBe(FivePerMilleRules::REPORTED);
});

it('ammette gli anni di imposta dal 2006 all\'anno prossimo', function (): void {
    expect(FivePerMilleRules::validYear(2005, '2026-06-01'))->toBeFalse()
        ->and(FivePerMilleRules::validYear(2006, '2026-06-01'))->toBeTrue()
        ->and(FivePerMilleRules::validYear(2027, '2026-06-01'))->toBeTrue()
        ->and(FivePerMilleRules::validYear(2028, '2026-06-01'))->toBeFalse();
});

it('compone il messaggio con nome e codice fiscale', function (): void {
    expect(FivePerMilleRules::text(null, 'Amici del Coro', '91234560123'))->toContain('Amici del Coro')->toContain('91234560123')
        ->and(FivePerMilleRules::text('Firma per {associazione}: {codice_fiscale}', '', '123'))->toBe('Firma per la nostra associazione: 123');
});
