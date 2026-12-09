<?php

declare(strict_types=1);

use App\Modules\Contabilita\Rules\AssetRules;
use App\Modules\Contabilita\Rules\ChartRules;

// Cespiti e ammortamenti (fase F3).

it('quote: metà il primo anno, mai oltre il costo', function (): void {
    expect(AssetRules::schedule(100000, 0, 2000, true, 2027, null, 2027, 2033))
        ->toBe([2027 => 10000, 2028 => 20000, 2029 => 20000, 2030 => 20000, 2031 => 20000, 2032 => 10000, 2033 => 0])
        ->and(AssetRules::schedule(100000, 0, 2000, false, 2027, null, 2027, 2028))->toBe([2027 => 20000, 2028 => 20000]);
});

it('dismissione: senza parte dell\'anno niente quota; con la parte, quota fino alla data e poi niente', function (): void {
    expect(AssetRules::schedule(100000, 0, 2000, true, 2027, 2029, 2027, 2031))->toBe([2027 => 10000, 2028 => 20000])
        ->and(AssetRules::schedule(100000, 0, 2000, true, 2027, 2029, 2027, 2031, AssetRules::STRAIGHT, 5000))->toBe([2027 => 10000, 2028 => 20000, 2029 => 10000])
        // Comprato e dismesso nello stesso anno: metà del primo anno, poi la parte.
        ->and(AssetRules::schedule(100000, 0, 2000, true, 2027, 2027, 2027, 2028, AssetRules::STRAIGHT, 5000))->toBe([2027 => 5000]);
});

it('bene di prima del gestionale: si parte dal primo anno con l\'ammortamento già fatto', function (): void {
    expect(AssetRules::schedule(100000, 70000, 2000, true, 2020, null, 2027, 2029))->toBe([2027 => 20000, 2028 => 10000, 2029 => 0]);
});

it('tipi di bene: conti del piano, aliquote valide, fondo giusto', function (): void {
    foreach (AssetRules::kinds() as $k) {
        expect(ChartRules::exists($k['account']))->toBeTrue()
            ->and($k['rate_bp'])->toBeGreaterThan(0)->toBeLessThanOrEqual(AssetRules::MAX_RATE_BP)
            ->and(ChartRules::exists(AssetRules::fundFor($k['account'])))->toBeTrue();
    }
    expect(AssetRules::fundFor(AssetRules::INTANGIBLE))->toBe('SP.B.I.F')->and(AssetRules::fundFor(AssetRules::TANGIBLE))->toBe('SP.B.II.F');
});

it('quote decrescenti: aliquota sul residuo di inizio anno, metà il primo anno (da verificare con i consulenti)', function (): void {
    expect(AssetRules::schedule(100000, 0, 2000, true, 2027, null, 2027, 2029, AssetRules::DECLINING))->toBe([2027 => 10000, 2028 => 18000, 2029 => 14400])
        ->and(AssetRules::schedule(100000, 0, 2000, false, 2027, null, 2027, 2028, AssetRules::DECLINING))->toBe([2027 => 20000, 2028 => 16000])
        // Quote costanti di partenza: come prima.
        ->and(AssetRules::schedule(100000, 0, 2000, false, 2027, null, 2027, 2028))->toBe(AssetRules::schedule(100000, 0, 2000, false, 2027, null, 2027, 2028, AssetRules::STRAIGHT));
});
