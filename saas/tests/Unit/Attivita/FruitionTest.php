<?php

declare(strict_types=1);

use App\Modules\Attivita\Rules\Fruition;

// Regola del già fruito (passo R1, dal plugin ActivityReset). Date inventate: oggi mercoledì 11 marzo 2026 alle 18:00.

function fruitCtx(array $held = [], array $sessions = []): array
{
    return ['today' => '2026-03-11', 'now' => '18:00', 'sessions' => $sessions, 'held' => $held];
}

it('una data è svolta prima di oggi, oppure oggi dopo l\'orario di inizio', function (): void {
    expect(Fruition::occurred('2026-03-10', '', '2026-03-11', '18:00'))->toBeTrue()
        ->and(Fruition::occurred('2026-03-11', '', '2026-03-11', '18:00'))->toBeFalse()
        ->and(Fruition::occurred('2026-03-11', '17:30', '2026-03-11', '18:00'))->toBeTrue()
        ->and(Fruition::occurred('2026-03-11', '18:30:00', '2026-03-11', '18:00'))->toBeFalse()
        ->and(Fruition::occurred('2026-03-12', '09:00', '2026-03-11', '18:00'))->toBeFalse();
});

it('incasso di una data: fruito solo se la data è svolta; data annullata o sparita mai', function (): void {
    $ctx = fruitCtx(sessions: ['a' => ['date' => '2026-03-11', 'start' => '17:00'], 'b' => ['date' => '2026-03-11', 'start' => '21:00']]);
    expect(Fruition::fruited('a', null, $ctx))->toBeTrue()
        ->and(Fruition::fruited('b', null, $ctx))->toBeFalse()
        ->and(Fruition::fruited('sparita', null, $ctx))->toBeFalse()
        ->and(Fruition::refundCents(2000, 'a', null, $ctx, []))->toBe(0)
        ->and(Fruition::refundCents(2000, 'b', null, $ctx, []))->toBe(2000);
});

it('incasso di un mese: fruito con una lezione già svolta; la restituzione rende le lezioni non tenute', function (): void {
    $march = ['2026-03-02', '2026-03-04', '2026-03-09', '2026-03-11', '2026-03-16', '2026-03-18', '2026-03-23', '2026-03-25', '2026-03-30'];
    $ctx = fruitCtx(held: ['2026-03-02', '2026-03-04', '2026-03-09', '2026-03-11']);
    // Svolte 2, 4 e 9 marzo (la lezione di oggi non conta senza orario): restano 6 su 9.
    expect(Fruition::fruited(null, '2026-03', $ctx))->toBeTrue()
        ->and(Fruition::fruited(null, '2026-04', $ctx))->toBeFalse()
        ->and(Fruition::refundCents(9000, null, '2026-03', $ctx, $march))->toBe(6000)
        ->and(Fruition::refundCents(4000, null, '2026-04', $ctx, []))->toBe(4000)
        // Prova dal 9 marzo: pagate 7 lezioni (9 → 30), svolta solo la prima: restano 6 su 7.
        ->and(Fruition::refundCents(7000, null, '2026-03', $ctx, $march, '2026-03-09'))->toBe(6000);
});

it('senza data né mese: fruito se l\'attività è cominciata', function (): void {
    expect(Fruition::fruited(null, null, fruitCtx(held: ['2026-03-02'])))->toBeTrue()
        ->and(Fruition::fruited(null, null, fruitCtx(held: ['2026-03-20'])))->toBeFalse()
        ->and(Fruition::fruited(null, '', fruitCtx(sessions: ['x' => ['date' => '2026-03-11', 'start' => '10:00']])))->toBeTrue()
        ->and(Fruition::refundCents(5000, null, null, fruitCtx(held: ['2026-03-02']), []))->toBe(0);
});
