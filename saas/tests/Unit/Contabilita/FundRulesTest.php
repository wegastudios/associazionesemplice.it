<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\FundShare;
use App\Modules\Contabilita\Rules\FundYears;

// Regole pure dei fondi (passo E1), con gli stessi numeri delle prove del plugin (FundShareTest, FundYearsTest).

it('la quota fissa non supera il pagamento, la percentuale si arrotonda per difetto', function (): void {
    expect(FundShare::cents('fixed', 200, 1000))->toBe(200)
        ->and(FundShare::cents('fixed', 200, 150))->toBe(150)
        ->and(FundShare::cents('percent', 2500, 2000))->toBe(500)
        ->and(FundShare::cents('percent', 3333, 1000))->toBe(333)
        ->and(FundShare::cents('percent', 99999, 1000))->toBe(1000)
        ->and(FundShare::cents(null, 200, 1000))->toBe(0)
        ->and(FundShare::cents('fixed', 200, 0))->toBe(0);
});

it('validazione ed etichette come il plugin', function (): void {
    expect(FundShare::validate(null, null, false))->toBe([])
        ->and(FundShare::validate('percent', 10001, true))->toBe(['La percentuale per il rimborso non può superare il 100%.'])
        ->and(FundShare::validate('fixed', 0, true))->toBe(['Indica quanto accantonare per il rimborso (importo o percentuale maggiori di zero).'])
        ->and(FundShare::validate('fixed', 200, false))->toBe(['Per accantonare il rimborso indica il referente (il volontario da rimborsare).'])
        ->and(FundShare::validate('altro', 200, true))->toBe(['Valore per il rimborso non valido.'])
        ->and(FundShare::label('percent', 2500))->toBe('25% di ogni pagamento')
        ->and(FundShare::label('percent', 2550))->toBe('25,5% di ogni pagamento')
        ->and(FundShare::label('fixed', 200))->toBe('2,00 € per ogni pagamento');
});

it('rimborsi e liberazioni coprono prima gli accantonamenti più vecchi', function (): void {
    $rows = FundYears::byYear([
        ['kind' => 'share', 'cents' => 10000, 'year' => 2026],
        ['kind' => 'share', 'cents' => 5000, 'year' => 2027],
        ['kind' => 'payout', 'cents' => 12000, 'year' => 2027],
    ]);
    expect($rows[2026])->toBe(['accrued' => 10000, 'settled' => 10000, 'unsettled' => 0])
        ->and($rows[2027])->toBe(['accrued' => 5000, 'settled' => 2000, 'unsettled' => 3000])
        ->and(FundYears::byYear([['kind' => 'share', 'cents' => 1000, 'year' => 2026], ['kind' => 'release', 'cents' => 400, 'year' => 2026]])[2026]['unsettled'])->toBe(600)
        ->and(FundYears::byYear([]))->toBe([]);
    $t = FundYears::totals([
        FundYears::byYear([['kind' => 'share', 'cents' => 1000, 'year' => 2026]]),
        FundYears::byYear([['kind' => 'share', 'cents' => 500, 'year' => 2026], ['kind' => 'payout', 'cents' => 500, 'year' => 2026]]),
    ]);
    expect($t[2026])->toBe(['accrued' => 1500, 'settled' => 500, 'unsettled' => 1000]);
});
