<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Rules\CourseCalendar;
use App\Modules\Attivita\Rules\RedDays;

// Giorni senza lezione (passo C3, dal plugin RedDays): festività calcolate, patrono, chiusure con la loro storia.

it('calcola Pasqua e le festività nazionali, con San Francesco dal 2026', function (): void {
    expect(RedDays::easter(2026))->toBe('2026-04-05')->and(RedDays::easter(2027))->toBe('2027-03-28')
        ->and(RedDays::national(2026)['2026-04-06'])->toBe('Lunedì dell\'Angelo')
        ->and(RedDays::national(2026)['2026-10-04'])->toBe('San Francesco d\'Assisi')
        ->and(isset(RedDays::national(2025)['2025-10-04']))->toBeFalse();
});

it('legge patrono e chiusure con i messaggi del plugin', function (): void {
    expect(RedDays::cleanPatron('29/6'))->toBe('06-29')->and(RedDays::patronText('06-29'))->toBe('29/06')
        ->and(fn () => RedDays::cleanPatron('31/2'))->toThrow(ActivityError::class, 'Festa del patrono: scrivi giorno e mese')
        ->and(RedDays::parseClosures('24/12/2026 - 06/01/2027 Vacanze di Natale')[0])->toBe(['from' => '2026-12-24', 'to' => '2027-01-06', 'note' => 'Vacanze di Natale'])
        ->and(fn () => RedDays::parseClosures("01/01/2026\nboh"))->toThrow(ActivityError::class, 'Chiusure, riga 2: scrivi ad esempio')
        ->and(fn () => RedDays::parseClosures('10/01/2026 - 01/01/2026'))->toThrow(ActivityError::class, 'le date non sono valide');
});

it('patrono e chiusure valgono da quando si salvano: le date passate non cambiano', function (): void {
    $history = RedDays::historyAfter([], '06-29', '14/08/2026 Ponte', '2026-06-01');
    expect(RedDays::betweenHistory('2025-06-01', '2026-08-31', $history))->not->toHaveKey('2025-06-29')
        ->and(RedDays::betweenHistory('2026-06-01', '2026-08-31', $history))->toHaveKey('2026-06-29')
        ->and(RedDays::betweenHistory('2026-06-01', '2026-08-31', $history)['2026-08-14'])->toBe('Ponte');
});

it('la scelta del corso vale dal giorno in cui si accende; spenta, smette da quel giorno', function (): void {
    $p = RedDays::periodsAfter('', true, '2026-03-01');
    expect($p)->toBe('2026-03-01:')->and(RedDays::inPeriods($p, '2026-02-28'))->toBeFalse()->and(RedDays::inPeriods($p, '2026-04-06'))->toBeTrue();
    $p = RedDays::periodsAfter($p, false, '2026-05-01');
    expect($p)->toBe('2026-03-01:2026-05-01')->and(RedDays::inPeriods($p, '2026-06-02'))->toBeFalse();
});

it('il calendario salta i giorni rossi, salvo «Tieni la lezione» e le presenze già segnate', function (): void {
    $red = ['2026-04-06' => 'Lunedì dell\'Angelo'];
    expect(CourseCalendar::dates([1], null, null, '2026-03-30', '2026-04-13', [], $red))->toBe(['2026-03-30', '2026-04-13'])
        ->and(CourseCalendar::dates([1], null, null, '2026-03-30', '2026-04-13', [['date' => '2026-04-06', 'action' => 'keep', 'new_date' => null]], $red))->toBe(['2026-03-30', '2026-04-06', '2026-04-13'])
        ->and(CourseCalendar::dates([1], null, null, '2026-03-30', '2026-04-13', [], $red, ['2026-04-06']))->toBe(['2026-03-30', '2026-04-06', '2026-04-13'])
        ->and(CourseCalendar::skipped([1], null, null, '2026-03-30', '2026-04-13', [], $red))->toBe([['date' => '2026-04-06', 'reason' => 'Lunedì dell\'Angelo']]);
});
