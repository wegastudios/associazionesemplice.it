<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Rules\MinuteSignRules;

// Lettura della firma PAdES, stato e tipi di file del verbale firmato. Dati inventati.

function signedDictionary(string $name, string $date = '20991214103000'): string
{
    return "%PDF-1.7\n5 0 obj\n<< /Type /Sig /ByteRange [0 120 2000 300] /Contents <00> /Name ({$name}) /M (D:{$date}) >>\nendobj\n%%EOF\n";
}

it('legge nomi e date di una firma digitale, anche di due firmatari', function (): void {
    $r = MinuteSignRules::pades(signedDictionary('Anna D\\(Amico\\)').signedDictionary('Luigi Bianchi', '20991215'));

    expect($r)->toBe(['signed' => true, 'names' => ['Anna D(Amico)', 'Luigi Bianchi'], 'dates' => ['2099-12-14', '2099-12-15']]);
});

it('legge i nomi in UTF-16', function (): void {
    expect(MinuteSignRules::pdfString("\xFE\xFF".mb_convert_encoding('Nicolò', 'UTF-16BE', 'UTF-8')))->toBe('Nicolò');
});

it('un PDF senza firma non è firmato digitalmente', function (): void {
    $r = MinuteSignRules::pades("%PDF-1.4\n1 0 obj << /Type /Catalog /Name (Non firma) >> endobj\n%%EOF");

    expect($r['signed'])->toBeFalse()->and($r['names'])->toBe([]);
});

it('dice lo stato e accetta solo PDF e foto', function (): void {
    expect(MinuteSignRules::kindFor('pdf', true))->toBe(MinuteSignRules::DIGITAL)
        ->and(MinuteSignRules::kindFor('pdf', false))->toBe(MinuteSignRules::HAND)
        ->and(MinuteSignRules::kindFor('jpg', false))->toBe(MinuteSignRules::HAND)
        ->and(MinuteSignRules::extensionOk('PDF'))->toBeTrue()
        ->and(MinuteSignRules::extensionOk('docx'))->toBeFalse()
        ->and(MinuteSignRules::label(null))->toBe('Da firmare')
        ->and(MinuteSignRules::label(MinuteSignRules::DIGITAL))->toBe('Firmato digitalmente');
});
