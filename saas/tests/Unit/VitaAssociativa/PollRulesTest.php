<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Rules\PollRules;

// Casi portati da BlockBRulesTest del plugin (votazioni e sondaggi).

it('calcola la finestra di voto', function (): void {
    $o = '2026-05-01 09:00:00';
    $c = '2026-05-10 18:00:00';
    expect(PollRules::status($o, $c, '2026-04-30 23:59:59'))->toBe(PollRules::UPCOMING)
        ->and(PollRules::status($o, $c, $o))->toBe(PollRules::OPEN)
        ->and(PollRules::status($o, $c, '2026-05-10 17:59:59'))->toBe(PollRules::OPEN)
        ->and(PollRules::status($o, $c, $c))->toBe(PollRules::CLOSED)
        ->and(PollRules::checkWindow($o, $c))->toBeNull()
        ->and(PollRules::checkWindow($c, $o))->not->toBeNull();
});

it('legge le date dei campi datetime-local', function (): void {
    expect(PollRules::parseLocal('2026-05-01T09:30'))->toBe('2026-05-01 09:30:00')
        ->and(PollRules::parseLocal('2026-02-30T09:30'))->toBeNull()
        ->and(PollRules::parseLocal('2026-05-01T25:00'))->toBeNull()
        ->and(PollRules::parseLocal(''))->toBeNull()
        ->and(PollRules::toLocal('2026-05-01 09:30:00'))->toBe('2026-05-01T09:30');
});

it('normalizza le opzioni', function (): void {
    expect(PollRules::normalizeOptions([' Sì ', 'no', '', 'NO', 'No']))->toBe(['Sì', 'no']);
    PollRules::normalizeOptions(['Solo una', 'solo una']);
})->throws(InvalidArgumentException::class);

it('dice chi ha diritto di votare', function (): void {
    expect(PollRules::isEligible(true, true, true))->toBeTrue()
        ->and(PollRules::isEligible(false, true, true))->toBeFalse() // tutore, ospite
        ->and(PollRules::isEligible(true, false, true))->toBeFalse() // sospeso, uscito, tessera scaduta
        ->and(PollRules::isEligible(true, true, false))->toBeFalse()
        ->and(PollRules::isEligible(true, true, true, false))->toBeFalse(); // livello che non vota o minorenne
});

it('spiega perché non si può votare', function (): void {
    expect(PollRules::cannotVoteReason(PollRules::OPEN, true, false))->toBe('')
        ->and(PollRules::cannotVoteReason(PollRules::OPEN, true, true))->toBe('Hai già votato.')
        ->and(PollRules::cannotVoteReason(PollRules::CLOSED, true, false))->not->toBe('')
        ->and(PollRules::cannotVoteReason(PollRules::UPCOMING, true, false))->not->toBe('')
        ->and(PollRules::cannotVoteReason(PollRules::OPEN, false, false))->not->toBe('');
});

it('controlla le scelte', function (): void {
    expect(PollRules::checkChoices(false, 0, [2, 2], [1, 2, 3]))->toBe([2])
        ->and(PollRules::checkChoices(true, 2, [1, 3], [1, 2, 3]))->toBe([1, 3]);
    foreach ([[false, 0, [1, 2]], [true, 1, [1, 2]], [false, 0, []], [false, 0, [9]]] as [$multiple, $max, $chosen]) {
        expect(fn () => PollRules::checkChoices($multiple, $max, $chosen, [1, 2, 3]))->toThrow(InvalidArgumentException::class);
    }
});

it('nel voto segreto non salva la persona', function (): void {
    expect(PollRules::ballotRows(5, true, 77, [1, 2]))->toBe([])
        ->and(PollRules::ballotRows(5, false, 77, [1])[0]['person_id'])->toBe(77);
});

it('conta i voti e decide chi vede i risultati', function (): void {
    $t = PollRules::tally([1, 2, 3], [1, 1, 2, 9]);
    expect($t)->toBe([1 => 2, 2 => 1, 3 => 0])
        ->and(PollRules::winners($t))->toBe([1])
        ->and(PollRules::winners([1 => 0]))->toBe([])
        ->and(PollRules::percent(2, 3))->toBe(67)
        ->and(PollRules::percent(0, 0))->toBe(0)
        ->and(PollRules::resultsVisible(true, false, PollRules::OPEN))->toBeTrue()
        ->and(PollRules::resultsVisible(false, true, PollRules::OPEN))->toBeFalse()
        ->and(PollRules::resultsVisible(false, true, PollRules::CLOSED))->toBeTrue()
        ->and(PollRules::resultsVisible(false, false, PollRules::CLOSED))->toBeFalse();
});
