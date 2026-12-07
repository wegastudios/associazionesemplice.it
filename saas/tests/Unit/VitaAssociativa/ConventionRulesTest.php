<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Rules\ConventionRules;

// Casi portati da BlockFRulesTest del plugin (convenzioni per i soci).

it('calcola lo stato a una data, con primo e ultimo giorno compresi', function (): void {
    $today = '2026-06-15';
    expect(ConventionRules::status(null, null, false, $today))->toBe(ConventionRules::STATUS_ACTIVE)
        ->and(ConventionRules::status('2026-06-15', '2026-06-15', false, $today))->toBe(ConventionRules::STATUS_ACTIVE)
        ->and(ConventionRules::status('2026-06-16', null, false, $today))->toBe(ConventionRules::STATUS_UPCOMING)
        ->and(ConventionRules::status(null, '2026-06-14', false, $today))->toBe(ConventionRules::STATUS_EXPIRED)
        ->and(ConventionRules::status(null, null, true, $today))->toBe(ConventionRules::STATUS_ARCHIVED)
        ->and(ConventionRules::status(null, '2026-01-01', true, $today))->toBe(ConventionRules::STATUS_ARCHIVED)
        ->and(ConventionRules::status('', '', false, $today))->toBe(ConventionRules::STATUS_ACTIVE)
        ->and(ConventionRules::isValidOn('2026-01-01', '2026-12-31', false, $today))->toBeTrue()
        ->and(ConventionRules::isValidOn('2026-01-01', '2026-06-14', false, $today))->toBeFalse()
        ->and(ConventionRules::isValidOn('2026-01-01', '2026-12-31', true, $today))->toBeFalse()
        ->and(ConventionRules::isValidOn('2026-07-01', null, false, $today))->toBeFalse();
});

it('controlla il periodo e segnala le convenzioni in scadenza', function (): void {
    expect(ConventionRules::checkPeriod(null, null))->toBeNull()
        ->and(ConventionRules::checkPeriod('2026-01-01', '2026-01-01'))->toBeNull()
        ->and(ConventionRules::checkPeriod('2026-02-01', '2026-01-01'))->not->toBeNull()
        ->and(ConventionRules::checkPeriod('2026-02-30', null))->not->toBeNull()
        ->and(ConventionRules::checkPeriod(null, 'domani'))->not->toBeNull();
    $today = '2026-06-15';
    expect(ConventionRules::isExpiring(null, '2026-06-15', false, $today))->toBeTrue()
        ->and(ConventionRules::isExpiring(null, '2026-07-15', false, $today))->toBeTrue() // 30 giorni compresi
        ->and(ConventionRules::isExpiring(null, '2026-07-16', false, $today))->toBeFalse()
        ->and(ConventionRules::isExpiring(null, null, false, $today))->toBeFalse()
        ->and(ConventionRules::isExpiring(null, '2026-06-14', false, $today))->toBeFalse()
        ->and(ConventionRules::isExpiring(null, '2026-06-20', true, $today))->toBeFalse();
});

it('decide a chi spetta: solo soci veri in regola e, se serve, del tipo scelto', function (): void {
    expect(ConventionRules::isEntitled('all', [], 'ordinary', true))->toBeTrue()
        ->and(ConventionRules::isEntitled('all', [], 'ordinary', false))->toBeFalse()
        ->and(ConventionRules::isEntitled('all', [], 'guest', true))->toBeFalse()
        ->and(ConventionRules::isEntitled('all', [], 'guardian', true))->toBeFalse()
        ->and(ConventionRules::isEntitled('types', ['volunteer'], 'volunteer', true))->toBeTrue()
        ->and(ConventionRules::isEntitled('types', ['volunteer'], 'ordinary', true))->toBeFalse()
        ->and(ConventionRules::cleanTypes(['ordinary', 'guest', ' founder ', 'ordinary', 5]))->toBe(['founder', 'ordinary'])
        ->and(ConventionRules::typesFromString('founder,ordinary,xx'))->toBe(['founder', 'ordinary'])
        ->and(ConventionRules::typesToString(['ordinary', 'volunteer']))->toBe('ordinary,volunteer');
});

it('ripulisce sito web e categorie', function (): void {
    expect(ConventionRules::normalizeWebsite('esempio.it'))->toBe('https://esempio.it')
        ->and(ConventionRules::normalizeWebsite('http://esempio.it/x'))->toBe('http://esempio.it/x')
        ->and(ConventionRules::normalizeWebsite('javascript:alert(1)'))->toBe('')
        ->and(ConventionRules::normalizeWebsite(''))->toBe('')
        ->and(ConventionRules::parseCategories("Salute\n salute ; Cultura,  Tempo   libero"))->toBe(['Salute', 'Cultura', 'Tempo libero'])
        ->and(ConventionRules::mergeCategories(['Salute', 'Altro'], ['salute', 'Sport', '']))->toBe(['Salute', 'Altro', 'Sport']);
});
