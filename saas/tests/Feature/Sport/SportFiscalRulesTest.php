<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Sport\Rules\SportFiscalRules as R;

// Le regole del lavoro sportivo dichiarate per le regole fiscali (valori di partenza di legge, da far controllare).

it('dichiara le regole del lavoro sportivo con i valori di partenza di legge', function (): void {
    $rules = app(FiscalRules::class);

    expect($rules->int(R::CONTRIBUTION_THRESHOLD))->toBe(500_000)
        ->and($rules->int(R::TAX_THRESHOLD, '2026-06-01'))->toBe(1_500_000)
        ->and($rules->int(R::WITHHOLDING))->toBe(2000)
        ->and($rules->int(R::VOLUNTEER_FLAT))->toBe(40_000)
        ->and($rules->int(R::RASD_DAY))->toBe(30)
        ->and(array_keys($rules->all()))->toContain(R::CONTRIBUTION_THRESHOLD, R::RASD_DAY);
});

it('tipi di rapporto e figure sono accesi di partenza', function (): void {
    $rules = app(FiscalRules::class);

    expect($rules->bool(R::kindKey('cococo')))->toBeTrue()
        ->and($rules->bool(R::roleKey('referee')))->toBeTrue()
        ->and(array_keys($rules->all()))->toContain('sport.kind.self_employed', 'sport.role.other');
});

it('le figure dell\'ente sono un elenco, vuoto di partenza', function (): void {
    $rules = app(FiscalRules::class);

    expect($rules->all()[R::FIGURES]->type)->toBe('list')
        ->and($rules->items(R::FIGURES))->toBe([])
        ->and($rules->itemLabels(R::FIGURES))->toBe([]);
});
