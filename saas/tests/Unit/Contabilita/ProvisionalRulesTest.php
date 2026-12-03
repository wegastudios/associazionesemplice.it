<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\ProvisionalRules as R;

// Regole pure del rendiconto provvisorio, con gli stessi numeri delle prove del plugin (BalanceWatchRulesTest).

it('riporta all\'anno intero quanto registrato finora', function (): void {
    expect(R::projection(3000, 1500, 90, 360))->toBe(['income' => 12000, 'expense' => 6000])
        ->and(R::projection(100, 100, 0, 365))->toBe(['income' => 0, 'expense' => 0])
        ->and(R::projection(500, 200, 400, 365))->toBe(['income' => 500, 'expense' => 200]);
});

it('aspetta i mesi minimi prima di fidarsi della tendenza', function (): void {
    expect(R::enoughData(80, 3))->toBeFalse()
        ->and(R::enoughData(90, 3))->toBeTrue()
        ->and(R::enoughData(30, 1))->toBeTrue();
});

it('avvisa delle spese non coperte e dell\'avanzo troppo alto oltre le soglie', function (): void {
    $a = R::alerts(10000, 11100, 10, 20);
    expect($a)->toBe([['kind' => R::UNCOVERED, 'gap' => 1100, 'percent' => 11]])
        ->and(R::alerts(10000, 11000, 10, 20))->toBe([])
        ->and(R::alerts(10000, 9000, 10, 20))->toBe([])
        ->and(R::alerts(12100, 10000, 10, 20))->toBe([['kind' => R::SURPLUS, 'gap' => 2100, 'percent' => 21]])
        ->and(R::alerts(12000, 10000, 10, 20))->toBe([])
        ->and(R::alerts(0, 500, 10, 20)[0]['percent'])->toBeNull()
        ->and(R::alerts(500, 0, 10, 20)[0]['kind'])->toBe(R::SURPLUS)
        ->and(R::alerts(0, 0, 10, 20))->toBe([])
        ->and(R::alerts(10000, 10600, 5, 20))->toHaveCount(1);
});

it('dice cosa fare, in italiano semplice', function (): void {
    expect(R::message(['kind' => R::UNCOVERED, 'gap' => 123456, 'percent' => 15]))->toContain('spese non sono coperte')->toContain('1.234,56')->toContain('15% in più')
        ->and(R::message(['kind' => R::SURPLUS, 'gap' => 100, 'percent' => null]))->toContain('consiglio direttivo');
});

it('conta i mesi dell\'anno fiscale, anche se non parte a gennaio', function (): void {
    expect(R::months('2026-01-01'))->toBe(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'])
        ->and(R::months('2025-07-01')[6])->toBe('2026-01')
        ->and(R::months('2025-07-01')[11])->toBe('2026-06')
        ->and(R::completedMonths('2026-07-15', '2026-07-01'))->toBe(0)
        ->and(R::completedMonths('2027-06-30', '2026-07-01'))->toBe(11)
        ->and(R::completedMonths('2026-04-02', '2026-01-01'))->toBe(3)
        ->and(R::monthRange('2024-02'))->toBe(['2024-02-01', '2024-02-29'])
        ->and(R::daysBetween('2026-01-01', '2026-01-31'))->toBe(31)
        ->and(R::daysBetween('2026-02-01', '2026-01-31'))->toBe(0);
});

it('prende dal preventivo la quota dei mesi conclusi', function (): void {
    expect(R::plannedShare(1200000, 3))->toBe(300000)
        ->and(R::plannedShare(1200000, 0))->toBe(0)
        ->and(R::plannedShare(1200000, 20))->toBe(1200000);
});
