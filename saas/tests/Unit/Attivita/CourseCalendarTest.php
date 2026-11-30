<?php

declare(strict_types=1);

use App\Modules\Attivita\Rules\CourseCalendar;
use App\Modules\Attivita\Rules\SessionRules;

// Il calendario unico delle lezioni (passo C1): stessi risultati delle copie di prima.

it('dà i giorni della settimana del corso, dentro il periodo del corso e quello chiesto, in ordine', function (): void {
    // Lunedì e mercoledì di marzo 2026.
    expect(CourseCalendar::dates([3, 1], null, null, '2026-03-01', '2026-03-12'))->toBe(['2026-03-02', '2026-03-04', '2026-03-09', '2026-03-11'])
        ->and(CourseCalendar::dates([1, 3], '2026-03-05', '2026-03-10', '2026-03-01', '2026-03-31'))->toBe(['2026-03-09'])
        ->and(CourseCalendar::dates([1], null, null, '2026-03-10', '2026-03-01'))->toBe([])
        ->and(CourseCalendar::dates([], null, null, '2026-03-01', '2026-03-31'))->toBe([]);
});

it('le funzioni di prima ora passano dal calendario unico e danno gli stessi risultati', function (): void {
    expect(SessionRules::lessonDates([1, 3], '2026-03-05', '2026-12-31', '2026-03-01', '2026-03-12'))->toBe(['2026-03-09', '2026-03-11'])
        ->and(SessionRules::courseDays([1, 3], '2026-03-05', '2026-03-12', '2026-03-01'))->toBe(['2026-03-09', '2026-03-11'])
        ->and(SessionRules::courseDays([1, 3], null, null, '2026-03-01'))->toBe([])
        ->and(count(SessionRules::courseDays([1], '2026-01-01', null, '2026-03-02', 14)))->toBe(3);
});
