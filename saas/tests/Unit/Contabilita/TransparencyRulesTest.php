<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\TransparencyRules;

it('scadenza nell\'anno dopo, giorno oltre la fine del mese portato all\'ultimo', function (): void {
    expect(TransparencyRules::due(2027, '06', 30))->toBe('2028-06-30')
        ->and(TransparencyRules::due(2027, '02', 31))->toBe('2028-02-29')
        ->and(TransparencyRules::due(2026, '02', 31))->toBe('2027-02-28')
        ->and(TransparencyRules::months())->toHaveCount(12)->and(TransparencyRules::months()['06'])->toBe('Giugno');
});

it('si pubblica dalla soglia in su, mai senza contributi', function (): void {
    expect(TransparencyRules::mustPublish(999_999, 1_000_000))->toBeFalse()
        ->and(TransparencyRules::mustPublish(1_000_000, 1_000_000))->toBeTrue()
        ->and(TransparencyRules::mustPublish(0, 0))->toBeFalse()
        ->and(TransparencyRules::mustPublish(100, 0))->toBeTrue();
});
