<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Xml;

use SimpleXMLElement;

/**
 * Legge i dati essenziali di una fattura ricevuta (FatturaPA): fornitore, tipo documento, numero, data e totale.
 * Non interpreta il resto: l'XML resta com'è arrivato. Un file che non si legge (firmato .p7m, danneggiato) non è un
 * errore per chi riceve: torna con `error` e l'operatore lo apre dal file.
 */
final class PassiveParser
{
    /**
     * @return array{doc_type: ?string, number: ?string, date: ?string, supplier_name: ?string, supplier_vat: ?string, supplier_tax_code: ?string, total_cents: ?int, error: ?string}
     */
    public static function parse(string $xml): array
    {
        $empty = ['doc_type' => null, 'number' => null, 'date' => null, 'supplier_name' => null, 'supplier_vat' => null, 'supplier_tax_code' => null, 'total_cents' => null];
        // Mai entità né DTD da un file che arriva da fuori.
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return $empty + ['error' => 'Il file contiene una definizione di documento non ammessa.'];
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($doc === false || $doc->getName() !== 'FatturaElettronica') {
            return $empty + ['error' => 'Il file non si legge come fattura elettronica (forse è firmato .p7m): aprilo dal file.'];
        }

        $name = self::text($doc, 'FatturaElettronicaHeader/CedentePrestatore/DatiAnagrafici/Anagrafica/Denominazione');
        if ($name === null) {
            $name = trim((self::text($doc, 'FatturaElettronicaHeader/CedentePrestatore/DatiAnagrafici/Anagrafica/Nome') ?? '').' '.(self::text($doc, 'FatturaElettronicaHeader/CedentePrestatore/DatiAnagrafici/Anagrafica/Cognome') ?? ''));
            $name = $name === '' ? null : $name;
        }
        $country = self::text($doc, 'FatturaElettronicaHeader/CedentePrestatore/DatiAnagrafici/IdFiscaleIVA/IdPaese');
        $code = self::text($doc, 'FatturaElettronicaHeader/CedentePrestatore/DatiAnagrafici/IdFiscaleIVA/IdCodice');
        $date = self::text($doc, 'FatturaElettronicaBody/DatiGenerali/DatiGeneraliDocumento/Data');

        return [
            'doc_type' => self::text($doc, 'FatturaElettronicaBody/DatiGenerali/DatiGeneraliDocumento/TipoDocumento'),
            'number' => self::text($doc, 'FatturaElettronicaBody/DatiGenerali/DatiGeneraliDocumento/Numero'),
            'date' => $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1 ? substr($date, 0, 10) : null,
            'supplier_name' => $name,
            'supplier_vat' => $code === null ? null : ($country ?? '').$code,
            'supplier_tax_code' => self::text($doc, 'FatturaElettronicaHeader/CedentePrestatore/DatiAnagrafici/CodiceFiscale'),
            'total_cents' => self::total($doc),
            'error' => null,
        ];
    }

    /** Totale del documento: ImportoTotaleDocumento, o la somma di imponibili e imposte dei riepiloghi. */
    private static function total(SimpleXMLElement $doc): ?int
    {
        $declared = self::cents(self::text($doc, 'FatturaElettronicaBody/DatiGenerali/DatiGeneraliDocumento/ImportoTotaleDocumento'));
        if ($declared !== null) {
            return $declared;
        }
        $sum = 0;
        $found = false;
        foreach ($doc->xpath("//*[local-name()='DatiRiepilogo']") ?: [] as $row) {
            foreach (['ImponibileImporto', 'Imposta'] as $tag) {
                $v = self::cents(self::text($row, $tag));
                if ($v !== null) {
                    $sum += $v;
                    $found = true;
                }
            }
        }

        return $found ? $sum : null;
    }

    /** «122.00» → 12200. */
    private static function cents(?string $value): ?int
    {
        if ($value === null || preg_match('/^-?\d{1,12}(\.\d{1,8})?$/', $value) !== 1) {
            return null;
        }

        return (int) round((float) $value * 100);
    }

    /** Il testo del primo elemento al percorso (nomi senza prefisso di namespace), tagliato; null se manca o è vuoto. */
    private static function text(SimpleXMLElement $node, string $path): ?string
    {
        $query = '.'.implode('', array_map(static fn (string $p): string => "/*[local-name()='{$p}']", explode('/', $path)));
        $found = $node->xpath($query);
        if (! is_array($found) || $found === []) {
            return null;
        }
        $text = trim((string) $found[0]);

        return $text === '' ? null : $text;
    }
}
