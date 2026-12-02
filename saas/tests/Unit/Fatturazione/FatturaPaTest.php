<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\InvoiceLine;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Data\Payment;
use App\Modules\Fatturazione\Rules\Amounts;
use App\Modules\Fatturazione\Rules\InvoiceRules;
use App\Modules\Fatturazione\Rules\InvoiceTotals;
use App\Modules\Fatturazione\Rules\Italian;
use App\Modules\Fatturazione\Xml\FatturaPaBuilder;
use App\Modules\Fatturazione\Xml\SchemaValidator;

// Dati finti: partite IVA con cifra di controllo corretta ma inesistenti.
function einvSeller(): Party
{
    return new Party('Associazione Esempio APS', null, null, '12345678903', '12345678903', 'Via Roma', '10', '00184', 'Roma', 'RM');
}

function einvCompany(): Party
{
    return new Party('Ditta Rossi S.r.l.', null, null, '01234567897', '01234567897', 'Via Milano', null, '20121', 'Milano', 'MI');
}

function einvPerson(): Party
{
    return new Party(null, 'Mario', 'Rossi', null, 'RSSMRA80A01H501U', 'Via Verdi', '3', '40121', 'Bologna', 'BO');
}

/** @param  list<InvoiceLine>  $lines */
function einvInvoice(array $lines, ?Party $buyer = null, string $regime = 'RF01', bool $stamp = false, string $type = 'TD01', string $code = '0000000'): Invoice
{
    return new Invoice(
        type: $type,
        number: '1/2027',
        date: '2027-03-15',
        seller: einvSeller(),
        sellerRegime: $regime,
        buyer: $buyer ?? einvCompany(),
        recipientCode: $code,
        recipientPec: null,
        lines: $lines,
        stampDuty: $stamp,
        payment: new Payment('MP05', 'IT60X0542811101000000123456', '2027-04-14'),
        notes: ['Sponsorizzazione «Festa d’estate» – edizione 2027'],
        relatedNumber: $type === 'TD04' ? '1/2026' : null,
        relatedDate: $type === 'TD04' ? '2026-12-20' : null,
    );
}

/** Controlli formali e schema ufficiale devono dare entrambi zero problemi. */
function einvAssertValid(Invoice $inv): string
{
    expect(InvoiceRules::validate($inv))->toBe([]);
    $xml = FatturaPaBuilder::build($inv, '00001');
    expect(SchemaValidator::validate($xml))->toBe([]);

    return $xml;
}

it('genera un XML valido per una prestazione di servizi con IVA al 22%', function (): void {
    $xml = einvAssertValid(einvInvoice([new InvoiceLine('Pubblicità sul sito, anno 2027', 1000, 50000, 22)]));
    expect($xml)->toContain('<ImponibileImporto>500.00</ImponibileImporto>')
        ->toContain('<Imposta>110.00</Imposta>')
        ->toContain('<ImportoTotaleDocumento>610.00</ImportoTotaleDocumento>')
        ->toContain('<EsigibilitaIVA>I</EsigibilitaIVA>')
        ->toContain('FPR12');
});

it('genera un XML valido per una sponsorizzazione a una persona fisica', function (): void {
    einvAssertValid(einvInvoice([new InvoiceLine('Sponsorizzazione torneo', 1000, 30000, 22)], einvPerson()));
});

it('genera un XML valido per una cessione esente con il bollo da 2 euro', function (): void {
    $inv = einvInvoice([new InvoiceLine('Cessione di materiale', 1000, 10000, 0, 'N4', 'Esente art. 10 DPR 633/72')], null, 'RF01', true);
    $xml = einvAssertValid($inv);
    expect($xml)->toContain('<BolloVirtuale>SI</BolloVirtuale>')->toContain('<ImportoBollo>2.00</ImportoBollo>')
        ->not->toContain('EsigibilitaIVA');
});

it('genera un XML valido per il regime forfettario senza IVA', function (): void {
    einvAssertValid(einvInvoice([new InvoiceLine('Corso di formazione', 2000, 4000, 0, 'N2.2', 'Operazione senza IVA, regime forfettario')], null, 'RF19', true));
});

it('genera un XML valido per una nota di credito con il riferimento alla fattura', function (): void {
    $xml = einvAssertValid(einvInvoice([new InvoiceLine('Storno parziale', 1000, 10000, 22)], null, 'RF01', false, 'TD04'));
    expect($xml)->toContain('<TipoDocumento>TD04</TipoDocumento>')->toContain('<DatiFattureCollegate>')->toContain('<IdDocumento>1/2026</IdDocumento>');
});

it('genera un XML valido per un cliente estero con il codice XXXXXXX', function (): void {
    $foreign = new Party('Acme Ltd', null, null, 'GB123456789', null, '1 High Street', null, '00000', 'London', null, 'GB');
    einvAssertValid(einvInvoice([new InvoiceLine('Licenza evento', 1000, 20000, 0, 'N3.2', 'Cessione non imponibile')], $foreign, 'RF01', true, 'TD01', 'XXXXXXX'));
});

it('mette più aliquote in righe di riepilogo separate e calcola l\'imposta sul gruppo', function (): void {
    $inv = einvInvoice([
        new InvoiceLine('Voce A', 1000, 333, 22),
        new InvoiceLine('Voce B', 1000, 333, 22),
        new InvoiceLine('Voce C', 1000, 1000, 10),
    ]);
    $summary = InvoiceTotals::summary($inv);
    expect($summary)->toHaveCount(2)
        ->and($summary[0]['rate'])->toBe(10)->and($summary[0]['tax'])->toBe(100)
        ->and($summary[1]['taxable'])->toBe(666)->and($summary[1]['tax'])->toBe(147) // 666 × 22% = 146,52 → 147
        ->and(InvoiceTotals::total($inv))->toBe(1000 + 100 + 666 + 147);
    einvAssertValid($inv);
});

it('calcola il totale di riga con quantità a millesimi', function (): void {
    expect((new InvoiceLine('x', 2500, 1999, 0, 'N4'))->totalCents())->toBe(4998) // 2,5 × 19,99 = 49,975 → 49,98
        ->and(Amounts::format(5))->toBe('0.05')->and(Amounts::format(-1250))->toBe('-12.50')
        ->and(Amounts::formatMilli(1500))->toBe('1.500');
});

it('chiede il bollo solo oltre 77,47 euro di righe senza IVA', function (): void {
    $sotto = einvInvoice([new InvoiceLine('x', 1000, 7747, 0, 'N4')]);
    $sopra = einvInvoice([new InvoiceLine('x', 1000, 7748, 0, 'N4')]);
    expect(InvoiceTotals::stampRequired($sotto))->toBeFalse()->and(InvoiceTotals::stampRequired($sopra))->toBeTrue()
        ->and(InvoiceRules::validate($sopra))->toContain('Le righe senza IVA superano 77,47 €: la marca da bollo da 2 € è dovuta.')
        ->and(InvoiceRules::validate($sotto))->toBe([]);
});

it('segnala i problemi formali con messaggi in italiano', function (): void {
    $bad = new Invoice(
        type: 'TD01', number: 'abc', date: '2027-02-30',
        seller: new Party('X', null, null, '12345678900', null, '', null, '1', '', 'roma'),
        sellerRegime: 'RF99',
        buyer: new Party(null, null, null, null, null, 'Via', null, '00100', 'Roma', 'RM'),
        recipientCode: 'abc', recipientPec: null,
        lines: [new InvoiceLine('', 0, 100, 0, null), new InvoiceLine('Voce', 1000, 100, 0, 'N2')],
    );
    $e = InvoiceRules::validate($bad);
    expect($e)->toContain('La data della fattura non è valida.')
        ->toContain('Il numero della fattura deve avere al massimo 20 caratteri e almeno una cifra.')
        ->toContain('Cedente: la partita IVA è obbligatoria e deve essere valida (11 cifre). Senza partita IVA l\'ente non può emettere fatture elettroniche.')
        ->toContain('Cedente: il regime fiscale non è valido.')
        ->toContain('Cliente: serve la partita IVA o il codice fiscale.')
        ->toContain('Riga 1: la descrizione è obbligatoria, al massimo 1000 caratteri.')
        ->toContain('Riga 1: la quantità deve essere maggiore di zero.')
        ->toContain('Riga 1: con IVA allo 0% serve la natura (esente, non imponibile, fuori campo…).')
        ->toContain('Riga 2: la natura «N2» non è valida (le generiche N2, N3 e N6 non si usano più).');
    expect(InvoiceRules::validate(einvInvoice([new InvoiceLine('x', 1000, 100, 22, 'N4')])))
        ->toContain('Riga 1: con aliquota maggiore di zero la natura non va indicata.');
});

it('chiede nota di credito completa e regime forfettario coerente', function (): void {
    $nc = new Invoice('TD04', '2/2027', '2027-03-15', einvSeller(), 'RF01', einvCompany(), '0000000', null, [new InvoiceLine('x', 1000, 100, 22)]);
    expect(InvoiceRules::validate($nc))->toContain('La nota di credito deve indicare numero e data della fattura che corregge.');
    expect(InvoiceRules::validate(einvInvoice([new InvoiceLine('x', 1000, 100, 22)], null, 'RF19')))
        ->toContain('Regime forfettario (RF19): le righe sono senza IVA con natura N2.2.');
});

it('controlla partita IVA, codice fiscale e testi', function (): void {
    expect(Italian::vatIdValid('12345678903'))->toBeTrue()->and(Italian::vatIdValid('12345678900'))->toBeFalse()
        ->and(Italian::vatIdValid('1234'))->toBeFalse()
        ->and(Italian::fiscalCodeShape('RSSMRA80A01H501U'))->toBeTrue()->and(Italian::fiscalCodeShape('123'))->toBeFalse()
        ->and(Italian::latin("Festa d’estate – 5 €\n  ok"))->toBe("Festa d'estate - 5 EUR ok")
        ->and(Italian::latin('Città 😀'))->toBe('Città');
});

it('rifiuta un XML che non rispetta lo schema', function (): void {
    expect(SchemaValidator::validate('<a/>'))->not->toBe([])
        ->and(SchemaValidator::validate('non xml'))->not->toBe([]);
});

it('dà al file il nome richiesto dallo SDI', function (): void {
    expect(FatturaPaBuilder::fileName(einvInvoice([new InvoiceLine('x', 1000, 100, 22)]), '00001'))->toBe('IT12345678903_00001.xml');
    expect(fn () => FatturaPaBuilder::build(einvInvoice([new InvoiceLine('x', 1000, 100, 22)]), 'troppo-lungo'))->toThrow(InvalidArgumentException::class);
});
