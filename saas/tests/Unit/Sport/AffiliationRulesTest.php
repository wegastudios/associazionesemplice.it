<?php

declare(strict_types=1);

use App\Modules\Sport\Rules\AffiliationRules as R;
use App\Modules\Sport\Rules\Expiry;

// Casi portati da BlockCRulesTest del plugin (stagione, affiliazione, tessera, tesseramento in blocco, promemoria).

function refusedAff(callable $fn): string
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return '';
}

it('la stagione si scrive come 2026 o 2025/2026', function (): void {
    expect(R::season(' 2026 '))->toBe('2026')
        ->and(R::season('2025-2026'))->toBe('2025/2026')
        ->and(R::season('2025/26'))->toBe('2025/2026')
        ->and(R::defaultSeason('2026-03-01'))->toBe('2025/2026')
        ->and(R::defaultSeason('2026-09-01'))->toBe('2026/2027')
        ->and(refusedAff(fn () => R::season('2025/2027')))->toContain('Scrivi la stagione');
});

it('controlla i dati dell\'affiliazione', function (): void {
    $a = R::cleanAffiliation(['body' => 'uisp', 'code' => ' AB123 ', 'season' => '2025/26', 'expires_on' => '2026-08-31', 'cost' => '120,50']);
    expect($a)->toMatchArray(['body' => 'uisp', 'body_label' => '', 'code' => 'AB123', 'season' => '2025/2026', 'expires_on' => '2026-08-31', 'cost_cents' => 12050]);

    $b = R::cleanAffiliation(['body' => 'other', 'body_label' => 'FIT', 'code' => '1', 'season' => '2026']);
    expect($b['body_label'])->toBe('FIT')->and($b['expires_on'])->toBeNull()->and($b['cost_cents'])->toBeNull()
        ->and(R::bodyLabel($b['body'], $b['body_label']))->toBe('FIT')
        ->and(R::bodyLabel('other', ''))->toBe('Altro ente')
        ->and(R::bodyLabel('coni', ''))->toBe('CONI / RAS');
});

it('rifiuta affiliazioni incomplete o con dati sbagliati', function (): void {
    $ok = ['body' => 'csen', 'code' => 'X1', 'season' => '2026'];
    expect(refusedAff(fn () => R::cleanAffiliation(['body' => 'boh'] + $ok)))->toContain("Scegli l'ente")
        ->and(refusedAff(fn () => R::cleanAffiliation(['body' => 'other'] + $ok)))->toContain("nome dell'ente")
        ->and(refusedAff(fn () => R::cleanAffiliation(['code' => ' '] + $ok)))->toContain('codice di affiliazione')
        ->and(refusedAff(fn () => R::cleanAffiliation(['expires_on' => '2026-02-30'] + $ok)))->toContain('scadenza non è valida')
        ->and(refusedAff(fn () => R::cleanAffiliation(['cost' => '-5'] + $ok)))->toContain('costo non è valido');
});

it('controlla i dati della tessera', function (): void {
    $c = R::cleanCard(['body' => 'acsi', 'card_number' => 'T-9', 'season' => '2026', 'issued_on' => '2026-01-02', 'expires_on' => '2026-12-31', 'card_type' => 'Atleta']);
    expect($c)->toMatchArray(['body' => 'acsi', 'card_number' => 'T-9', 'card_type' => 'Atleta', 'issued_on' => '2026-01-02', 'expires_on' => '2026-12-31', 'cost_cents' => null])
        ->and(refusedAff(fn () => R::cleanCard(['body' => 'acsi', 'season' => '2026', 'issued_on' => '2026-02-01', 'expires_on' => '2026-01-01'])))->toContain('non può scadere prima');
});

it('il tesseramento in blocco salta chi ha già la tessera', function (): void {
    expect(R::newCardTargets(['a', 'b', 'c', 'c', '', 'e'], ['a', 'b']))->toBe(['c', 'e'])
        ->and(R::newCardTargets([], ['a']))->toBe([]);
});

it('i promemoria partono in scadenza e per 30 giorni dopo', function (): void {
    expect(R::reminderKind('aff', Expiry::EXPIRING, 3))->toBe('aff_soon')
        ->and(R::reminderKind('card', Expiry::EXPIRED, -1))->toBe('card_expired')
        ->and(R::reminderKind('card', Expiry::EXPIRED, -60))->toBe('')
        ->and(R::reminderKind('aff', Expiry::VALID, 400))->toBe('');
});

it('lo stato di scadenza: senza data in regola, in scadenza nel preavviso, scaduta dopo il giorno', function (): void {
    expect(Expiry::status(null, '2026-06-01'))->toBe(Expiry::VALID)
        ->and(Expiry::status('2026-06-01', '2026-06-01'))->toBe(Expiry::EXPIRING)
        ->and(Expiry::status('2026-06-30', '2026-06-01', 30))->toBe(Expiry::EXPIRING)
        ->and(Expiry::status('2026-07-02', '2026-06-01', 30))->toBe(Expiry::VALID)
        ->and(Expiry::status('2026-05-31', '2026-06-01'))->toBe(Expiry::EXPIRED)
        ->and(Expiry::itDate('2026-03-09'))->toBe('09/03/2026');
});

it('sesso e luogo di nascita si leggono dal codice fiscale, anche con l\'omocodia', function (): void {
    expect(R::sexFromTaxCode('RSSMRA85T10A562S'))->toBe('M')->and(R::sexFromTaxCode('RSSMRA85T50A562S'))->toBe('F')
        ->and(R::sexFromTaxCode('RSSMRA85T1LA56NS'))->toBe('M')->and(R::birthPlaceCode('RSSMRA85T1LA56NS'))->toBe('A562')
        ->and(R::sexFromTaxCode('troppo corto'))->toBe('')->and(R::birthPlaceCode(''))->toBe('');
});

it('una riga del file per i portali ha le stesse colonne dell\'intestazione', function (): void {
    $row = R::csvRow(['first_name' => 'Mario', 'last_name' => 'Rossi', 'tax_code' => 'rssmra85t10a562s', 'birth_date' => '1985-12-10', 'address' => ' Via Roma 1, 00100 Roma ',
        'email' => 'm@example.com', 'phone' => '333'], 'Socio', ['discipline' => 'Yoga']);
    expect($row)->toBe(['Mario', 'Rossi', 'RSSMRA85T10A562S', '10/12/1985', 'A562', 'M', 'Via Roma 1, 00100 Roma', 'm@example.com', '333', 'Socio', '', 'Yoga'])
        ->and(count($row))->toBe(count(R::csvHeader()));
});
