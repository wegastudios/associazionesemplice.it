<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Xml\PassiveParser;

// Fatture ricevute inventate: partite IVA di prova.
function passiveXml(string $total = '<ImportoTotaleDocumento>122.00</ImportoTotaleDocumento>', string $supplier = '<Denominazione>Fornitore Uno S.r.l.</Denominazione>'): string
{
    return <<<XML
    <?xml version="1.0" encoding="UTF-8"?>
    <p:FatturaElettronica xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2" versione="FPR12">
      <FatturaElettronicaHeader>
        <CedentePrestatore>
          <DatiAnagrafici>
            <IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>01234567897</IdCodice></IdFiscaleIVA>
            <CodiceFiscale>01234567897</CodiceFiscale>
            <Anagrafica>{$supplier}</Anagrafica>
          </DatiAnagrafici>
        </CedentePrestatore>
      </FatturaElettronicaHeader>
      <FatturaElettronicaBody>
        <DatiGenerali>
          <DatiGeneraliDocumento>
            <TipoDocumento>TD01</TipoDocumento><Divisa>EUR</Divisa><Data>2027-03-15</Data><Numero>FT/77</Numero>
            {$total}
          </DatiGeneraliDocumento>
        </DatiGenerali>
        <DatiBeniServizi>
          <DatiRiepilogo><AliquotaIVA>22.00</AliquotaIVA><ImponibileImporto>100.00</ImponibileImporto><Imposta>22.00</Imposta></DatiRiepilogo>
        </DatiBeniServizi>
      </FatturaElettronicaBody>
    </p:FatturaElettronica>
    XML;
}

it('legge fornitore, tipo, numero, data e totale', function (): void {
    $r = PassiveParser::parse(passiveXml());

    expect($r)->toMatchArray([
        'doc_type' => 'TD01', 'number' => 'FT/77', 'date' => '2027-03-15', 'supplier_name' => 'Fornitore Uno S.r.l.',
        'supplier_vat' => 'IT01234567897', 'supplier_tax_code' => '01234567897', 'total_cents' => 12200, 'error' => null,
    ]);
});

it('senza il totale dichiarato lo somma dai riepiloghi, e il fornitore persona fisica usa nome e cognome', function (): void {
    $r = PassiveParser::parse(passiveXml('', '<Nome>Mario</Nome><Cognome>Rossi</Cognome>'));

    expect($r['total_cents'])->toBe(12200)->and($r['supplier_name'])->toBe('Mario Rossi');
});

it('un file che non si legge torna con l\'avviso, senza eccezioni', function (): void {
    expect(PassiveParser::parse('MIIGxyz-non-xml')['error'])->toContain('non si legge')
        ->and(PassiveParser::parse('<altro/>')['error'])->not->toBeNull()
        ->and(PassiveParser::parse('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><FatturaElettronica/>')['error'])->toContain('non ammessa');
});
