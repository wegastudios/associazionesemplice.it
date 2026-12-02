<?php

declare(strict_types=1);

use App\Modules\Sport\Rules\SportCatalog;

// Casi portati da SportCatalogTest del plugin, più aggiunta e rimozione sull'elenco.

it('clean toglie spazi e tag e taglia a 60 caratteri', function (): void {
    expect(SportCatalog::clean(' Judo '))->toBe('Judo')
        ->and(SportCatalog::clean("<b>Yoga</b>\n  dolce"))->toBe('Yoga dolce')
        ->and(mb_strlen((string) SportCatalog::clean(str_repeat('x', 90))))->toBe(60);
});

it('uno sport vuoto è null', function (): void {
    expect(SportCatalog::clean('   '))->toBeNull()->and(SportCatalog::clean(''))->toBeNull();
});

it('l\'elenco di base non ha doppioni', function (): void {
    $s = SportCatalog::defaults();
    expect(count($s))->toBe(count(array_unique($s)))->and($s)->toContain('Danza sportiva', 'Scacchi', "Tiro con l'arco");
});

it('normalize toglie i doppioni e ordina', function (): void {
    expect(SportCatalog::normalize(['yoga', 'Yoga', 'Pilates', '', 'Judo']))->toBe(['Judo', 'Pilates', 'Yoga']);
});

it('parse accetta righe e punto e virgola', function (): void {
    expect(SportCatalog::parse("Yoga\r\nPilates;Zumba\n\n"))->toBe(['Yoga', 'Pilates', 'Zumba']);
});

it('add e remove lavorano senza badare alle maiuscole', function (): void {
    $list = SportCatalog::add(['Judo'], "Yoga\njudo");
    expect($list)->toBe(['judo', 'Yoga'])
        ->and(SportCatalog::remove($list, ' YOGA '))->toBe(['judo']);
});

it('l\'elenco non supera il massimo', function (): void {
    $many = array_map(static fn (int $i): string => 'Sport '.str_pad((string) $i, 4, '0', STR_PAD_LEFT), range(1, 400));
    expect(SportCatalog::normalize($many))->toHaveCount(SportCatalog::MAX);
});
