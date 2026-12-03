<?php

declare(strict_types=1);

use App\Modules\Attivita\Rules\AttestatoRules as R;

// Casi portati da AttestatoRulesTest del plugin (Pro 1.3.29).

it('impostazioni di partenza e pulizia', function (): void {
    $d = R::defaults();
    expect($d['enabled'])->toBe(0)->and($d['signers'])->toBe('president')->and($d['min_pct'])->toBe(75)->and($d['custom_text'])->toBe('');
    $c = R::clean(['enabled' => '1', 'signers' => 'altro', 'min_pct' => '140', 'signer_person_id' => ' abc ', 'custom_text' => " <b>Testo</b>\n con  spazi "]);
    expect($c['enabled'])->toBe(1)->and($c['signers'])->toBe('president')->and($c['min_pct'])->toBe(100)->and($c['signer_person_id'])->toBe('abc')
        ->and($c['custom_text'])->toBe('Testo con spazi')
        ->and(R::clean(['min_pct' => 'x'])['min_pct'])->toBe(75)
        ->and(R::signerRoles('both'))->toBe(['president', 'staff'])->and(R::signerRoles('staff'))->toBe(['staff'])->and(R::signerRoles(''))->toBe(['president']);
});

it('minuti tra due orari', function (): void {
    expect(R::minutesBetween('18:30', '20:00'))->toBe(90)->and(R::minutesBetween('9:00', '10:00:00'))->toBe(60)
        ->and(R::minutesBetween('20:00', '18:30'))->toBeNull()->and(R::minutesBetween('18:30', null))->toBeNull()
        ->and(R::minutesBetween('', ''))->toBeNull()->and(R::minutesBetween('25:00', '26:00'))->toBeNull();
});

it('minuti di una lezione con orari, date uniche e lezioni spostate', function (): void {
    $lessons = [
        ['type' => 'weekly', 'day' => 1, 'start' => '18:00', 'end' => '19:30', 'from' => null, 'until' => null],
        ['type' => 'weekly', 'day' => 3, 'start' => '18:00', 'end' => '19:00', 'from' => '2026-01-01', 'until' => null],
        ['type' => 'weekly', 'day' => 5, 'start' => null, 'end' => null, 'from' => null, 'until' => null],
        ['type' => 'single', 'date' => '2025-12-20', 'start' => '10:00', 'end' => '12:00'],
    ];
    $ex = [
        ['action' => 'move', 'lesson_date' => '2025-11-03', 'new_date' => '2025-11-04', 'new_start' => '17:00', 'new_end' => '19:00'],
        ['action' => 'move', 'lesson_date' => '2025-11-10', 'new_date' => '2025-11-12', 'new_start' => null, 'new_end' => null],
    ];
    expect(R::courseMinutes($lessons, $ex, '2025-11-17'))->toBe(90)
        ->and(R::courseMinutes($lessons, $ex, '2025-11-19'))->toBeNull()
        ->and(R::courseMinutes($lessons, $ex, '2026-01-07'))->toBe(60)
        ->and(R::courseMinutes($lessons, $ex, '2025-11-21'))->toBeNull()
        ->and(R::courseMinutes($lessons, $ex, '2025-12-20'))->toBe(120)
        ->and(R::courseMinutes($lessons, $ex, '2025-11-04'))->toBe(120)
        ->and(R::courseMinutes($lessons, $ex, '2025-11-12'))->toBe(90);
});

it('somma dei minuti e ore all\'italiana', function (): void {
    $mins = ['2025-11-03' => 90, '2025-11-10' => 90, '2025-11-17' => null];
    expect(R::sumMinutes(['2025-11-03' => 1, '2025-11-10' => 1, '2025-11-17' => 0], $mins))->toBe(180)
        ->and(R::sumMinutes(['2025-11-03' => 1, '2025-11-17' => 1], $mins))->toBeNull()
        ->and(R::sumMinutes(['2025-11-03' => 0], $mins))->toBeNull()
        ->and(R::hoursLabel(90))->toBe('1,5')->and(R::hoursLabel(600))->toBe('10')->and(R::hoursLabel(100))->toBe('1,67')->and(R::hoursLabel(15))->toBe('0,25');
});

it('la soglia di presenze', function (): void {
    expect(R::reaches(3, 4, 75))->toBeTrue()->and(R::reaches(2, 3, 75))->toBeFalse()->and(R::reaches(7, 9, 75))->toBeTrue()->and(R::reaches(6, 9, 75))->toBeFalse()
        ->and(R::reaches(0, 0, 0))->toBeFalse()->and(R::reaches(0, 5, 0))->toBeFalse()
        ->and(R::needed(9, 75))->toBe(7)->and(R::needed(4, 75))->toBe(3)->and(R::pct(2, 3))->toBe(66)->and(R::pct(0, 0))->toBe(0);
});

it('l\'attestato si rilascia dal giorno dopo l\'ultimo incontro', function (): void {
    $o = R::outcome(8, 10, 75, '2026-06-15', '2026-06-15');
    expect($o['reaches'])->toBeTrue()->and($o['eligible'])->toBeFalse()->and($o['available_from'])->toBe('2026-06-16')
        ->and(R::outcome(8, 10, 75, '2026-06-15', '2026-06-16')['eligible'])->toBeTrue();
    $low = R::outcome(5, 10, 75, '2026-06-15', '2026-07-01');
    expect($low['eligible'])->toBeFalse()->and($low['needed'])->toBe(8)->and($low['pct'])->toBe(50)
        ->and(R::outcome(8, 10, 75, '', '2026-07-01')['eligible'])->toBeFalse();
});

it('i periodi', function (): void {
    expect(R::coursePeriod('2025-09-01', '2026-08-31'))->toBe(['2025-09-01', '2026-08-31'])
        ->and(R::coursePeriod('2025-09-01', '2026-08-31', '2025-10-06', '2026-05-31'))->toBe(['2025-10-06', '2026-05-31'])
        ->and(R::coursePeriod('2025-09-01', '2026-08-31', '2024-01-01', '2027-01-01'))->toBe(['2025-09-01', '2026-08-31'])
        ->and(R::customPeriod('2026-01-10', '2026-03-31'))->toBe(['2026-01-10', '2026-03-31']);
    expect(fn () => R::customPeriod('2026-03-31', '2026-01-10'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => R::customPeriod('2026-02-30', '2026-03-31'))->toThrow(InvalidArgumentException::class);
});

it('il numero è progressivo per anno e si riusa per lo stesso attestato', function (): void {
    $issued = [
        ['activity_id' => 'a5', 'person_id' => 'p1', 'period_from' => '2025-09-01', 'period_to' => '2026-08-31', 'year' => 2026, 'numero' => 1],
        ['activity_id' => 'a5', 'person_id' => 'p2', 'period_from' => '2025-09-01', 'period_to' => '2026-08-31', 'year' => 2026, 'numero' => 2],
        ['activity_id' => 'a9', 'person_id' => 'p1', 'period_from' => '2024-09-01', 'period_to' => '2025-08-31', 'year' => 2025, 'numero' => 7],
    ];
    expect(R::pickNumber($issued, 'a5', 'p2', '2025-09-01', '2026-08-31', 2027))->toBe(['year' => 2026, 'numero' => 2, 'reused' => true])
        ->and(R::pickNumber($issued, 'a5', 'p3', '2025-09-01', '2026-08-31', 2026))->toBe(['year' => 2026, 'numero' => 3, 'reused' => false])
        ->and(R::pickNumber($issued, 'a5', 'p1', '2026-01-01', '2026-03-31', 2026))->toBe(['year' => 2026, 'numero' => 3, 'reused' => false])
        ->and(R::pickNumber($issued, 'a5', 'p3', '2026-09-01', '2027-08-31', 2027))->toBe(['year' => 2027, 'numero' => 1, 'reused' => false])
        ->and(R::nextNumber(null))->toBe(1)->and(R::nextNumber(7))->toBe(8);
});

it('il testo con e senza ore', function (): void {
    $v = ['nome' => 'Anna', 'cognome' => 'Rossi', 'attivita' => 'Yoga', 'dal' => '2025-09-01', 'al' => '2026-06-30', 'presenze' => 20, 'totale' => 25, 'minuti' => 1800, 'associazione' => 'ASD Prova'];
    expect(R::render(R::DEFAULT_TEXT, $v))->toBe('Si attesta che Anna Rossi ha partecipato a «Yoga» dal 01/09/2025 al 30/06/2026, con 20 presenze su 25 incontri, per un totale di 30 ore.')
        ->and(R::withoutHours(R::DEFAULT_TEXT))->toBe(R::DEFAULT_TEXT_NO_HOURS);
    $v['minuti'] = null;
    expect(R::render(R::DEFAULT_TEXT, $v))->toBe('Si attesta che Anna Rossi ha partecipato a «Yoga» dal 01/09/2025 al 30/06/2026, con 20 presenze su 25 incontri.')
        ->and(R::render('{nome} ha fatto {presenze} incontri con {associazione}; in tutto {ore} ore.', $v))->toBe('Anna ha fatto 20 incontri con ASD Prova.')
        ->and(R::render('  ', $v))->toBe(R::render(R::DEFAULT_TEXT, $v));
});

it('i segnaposto si sostituiscono in un solo passaggio', function (): void {
    $v = ['nome' => '{cognome}', 'cognome' => 'Rossi', 'attivita' => 'Corso {ore}', 'dal' => '2026-01-01', 'al' => '2026-01-31', 'presenze' => 1, 'totale' => 1, 'minuti' => 60, 'associazione' => ''];
    expect(R::render('{nome} {cognome} · {attivita} · {ore}', $v))->toBe('{cognome} Rossi · Corso {ore} · 1');
});

it('la riga in fondo di partenza e la lunghezza massima', function (): void {
    expect(R::DEFAULT_FOOTER)->toBe('Attestato di partecipazione rilasciato dall\'associazione. Non costituisce titolo formativo riconosciuto.')
        ->and(strlen(R::cleanText(str_repeat('a', 400), R::MAX_FOOTER)))->toBe(300);
});
