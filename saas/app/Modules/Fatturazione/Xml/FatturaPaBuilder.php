<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Xml;

use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Rules\Amounts;
use App\Modules\Fatturazione\Rules\InvoiceLimits;
use App\Modules\Fatturazione\Rules\InvoiceTotals;
use App\Modules\Fatturazione\Rules\Italian;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Genera l'XML FatturaPA 1.2.2 (formato FPR12, fattura verso privati e imprese). Non controlla i dati: prima si
 * passa da `InvoiceRules::validate`, dopo da `SchemaValidator`. Il trasmittente è l'ente stesso; se l'invio passa dal
 * ponte, l'intermediario lo sostituisce nel proprio invio.
 * Fonte: specifiche tecniche FatturaPA 1.2.2, Agenzia delle Entrate.
 */
final class FatturaPaBuilder
{
    public const NS = 'http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2';

    /** @param  string  $progressive  progressivo di invio: 1-5 caratteri alfanumerici (compare anche nel nome del file) */
    public static function build(Invoice $inv, string $progressive, ?InvoiceLimits $limits = null): string
    {
        if (preg_match('/^[A-Za-z0-9]{1,5}$/', $progressive) !== 1) {
            throw new InvalidArgumentException('Progressivo di invio non valido.');
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NS, 'p:FatturaElettronica');
        $root->setAttribute('versione', 'FPR12');
        $doc->appendChild($root);

        $header = self::child($doc, $root, 'FatturaElettronicaHeader');
        $tx = self::child($doc, $header, 'DatiTrasmissione');
        $id = self::child($doc, $tx, 'IdTrasmittente');
        self::text($doc, $id, 'IdPaese', 'IT');
        self::text($doc, $id, 'IdCodice', (string) ($inv->seller->fiscalCode !== null && $inv->seller->fiscalCode !== '' ? $inv->seller->fiscalCode : $inv->seller->vatId));
        self::text($doc, $tx, 'ProgressivoInvio', $progressive);
        self::text($doc, $tx, 'FormatoTrasmissione', 'FPR12');
        self::text($doc, $tx, 'CodiceDestinatario', $inv->recipientCode);
        if ($inv->recipientCode === '0000000' && $inv->recipientPec !== null && $inv->recipientPec !== '') {
            self::text($doc, $tx, 'PECDestinatario', $inv->recipientPec);
        }

        $seller = self::child($doc, $header, 'CedentePrestatore');
        $sd = self::child($doc, $seller, 'DatiAnagrafici');
        $sid = self::child($doc, $sd, 'IdFiscaleIVA');
        self::text($doc, $sid, 'IdPaese', $inv->seller->country);
        self::text($doc, $sid, 'IdCodice', (string) $inv->seller->vatId);
        if ($inv->seller->fiscalCode !== null && $inv->seller->fiscalCode !== '') {
            self::text($doc, $sd, 'CodiceFiscale', $inv->seller->fiscalCode);
        }
        self::anagrafica($doc, $sd, $inv->seller);
        self::text($doc, $sd, 'RegimeFiscale', $inv->sellerRegime);
        self::address($doc, $seller, 'Sede', $inv->seller);

        $buyer = self::child($doc, $header, 'CessionarioCommittente');
        $bd = self::child($doc, $buyer, 'DatiAnagrafici');
        if ($inv->buyer->vatId !== null && $inv->buyer->vatId !== '') {
            $bid = self::child($doc, $bd, 'IdFiscaleIVA');
            self::text($doc, $bid, 'IdPaese', $inv->buyer->country);
            self::text($doc, $bid, 'IdCodice', $inv->buyer->vatId);
        }
        if ($inv->buyer->fiscalCode !== null && $inv->buyer->fiscalCode !== '') {
            self::text($doc, $bd, 'CodiceFiscale', $inv->buyer->fiscalCode);
        }
        self::anagrafica($doc, $bd, $inv->buyer);
        self::address($doc, $buyer, 'Sede', $inv->buyer);

        $body = self::child($doc, $root, 'FatturaElettronicaBody');
        self::general($doc, $body, $inv, $limits);
        self::goods($doc, $body, $inv);
        self::payment($doc, $body, $inv);

        $xml = $doc->saveXML();
        if ($xml === false) {
            throw new InvalidArgumentException('Impossibile generare l\'XML.');
        }

        return $xml;
    }

    /** Nome del file come lo vuole lo SDI: IT + identificativo del trasmittente + «_» + progressivo + .xml. */
    public static function fileName(Invoice $inv, string $progressive): string
    {
        $code = $inv->seller->fiscalCode !== null && $inv->seller->fiscalCode !== '' ? $inv->seller->fiscalCode : (string) $inv->seller->vatId;

        return 'IT'.$code.'_'.$progressive.'.xml';
    }

    private static function general(DOMDocument $doc, DOMElement $body, Invoice $inv, ?InvoiceLimits $limits): void
    {
        $general = self::child($doc, $body, 'DatiGenerali');
        $d = self::child($doc, $general, 'DatiGeneraliDocumento');
        self::text($doc, $d, 'TipoDocumento', $inv->type);
        self::text($doc, $d, 'Divisa', 'EUR');
        self::text($doc, $d, 'Data', $inv->date);
        self::text($doc, $d, 'Numero', $inv->number);
        if ($inv->stampDuty) {
            $stamp = self::child($doc, $d, 'DatiBollo');
            self::text($doc, $stamp, 'BolloVirtuale', 'SI');
            self::text($doc, $stamp, 'ImportoBollo', Amounts::format($limits->stampAmount ?? InvoiceTotals::STAMP_CENTS));
        }
        self::text($doc, $d, 'ImportoTotaleDocumento', Amounts::format(InvoiceTotals::total($inv)));
        foreach ($inv->notes as $note) {
            self::text($doc, $d, 'Causale', $note);
        }
        if ($inv->type === 'TD04' && $inv->relatedNumber !== null && $inv->relatedDate !== null) {
            $related = self::child($doc, $general, 'DatiFattureCollegate');
            self::text($doc, $related, 'IdDocumento', $inv->relatedNumber);
            self::text($doc, $related, 'Data', $inv->relatedDate);
        }
    }

    private static function goods(DOMDocument $doc, DOMElement $body, Invoice $inv): void
    {
        $goods = self::child($doc, $body, 'DatiBeniServizi');
        foreach ($inv->lines as $i => $line) {
            $l = self::child($doc, $goods, 'DettaglioLinee');
            self::text($doc, $l, 'NumeroLinea', (string) ($i + 1));
            self::text($doc, $l, 'Descrizione', $line->description);
            self::text($doc, $l, 'Quantita', Amounts::formatMilli($line->quantityMilli));
            if ($line->unit !== null && $line->unit !== '') {
                self::text($doc, $l, 'UnitaMisura', $line->unit);
            }
            self::text($doc, $l, 'PrezzoUnitario', Amounts::format($line->unitPriceCents));
            self::text($doc, $l, 'PrezzoTotale', Amounts::format($line->totalCents()));
            self::text($doc, $l, 'AliquotaIVA', Amounts::format($line->vatRate * 100));
            if ($line->nature !== null) {
                self::text($doc, $l, 'Natura', $line->nature);
            }
        }
        foreach (InvoiceTotals::summary($inv) as $row) {
            $r = self::child($doc, $goods, 'DatiRiepilogo');
            self::text($doc, $r, 'AliquotaIVA', Amounts::format($row['rate'] * 100));
            if ($row['nature'] !== null) {
                self::text($doc, $r, 'Natura', $row['nature']);
            }
            self::text($doc, $r, 'ImponibileImporto', Amounts::format($row['taxable']));
            self::text($doc, $r, 'Imposta', Amounts::format($row['tax']));
            if ($row['rate'] > 0) {
                self::text($doc, $r, 'EsigibilitaIVA', 'I');
            }
            if ($row['reference'] !== null && $row['reference'] !== '') {
                self::text($doc, $r, 'RiferimentoNormativo', $row['reference']);
            }
        }
    }

    private static function payment(DOMDocument $doc, DOMElement $body, Invoice $inv): void
    {
        $p = $inv->payment;
        if ($p === null) {
            return;
        }
        $pay = self::child($doc, $body, 'DatiPagamento');
        self::text($doc, $pay, 'CondizioniPagamento', 'TP02');
        $detail = self::child($doc, $pay, 'DettaglioPagamento');
        self::text($doc, $detail, 'ModalitaPagamento', $p->mode);
        if ($p->dueDate !== null && $p->dueDate !== '') {
            self::text($doc, $detail, 'DataScadenzaPagamento', $p->dueDate);
        }
        self::text($doc, $detail, 'ImportoPagamento', Amounts::format(InvoiceTotals::total($inv)));
        if ($p->iban !== null && $p->iban !== '') {
            self::text($doc, $detail, 'IBAN', $p->iban);
        }
    }

    private static function anagrafica(DOMDocument $doc, DOMElement $parent, Party $party): void
    {
        $a = self::child($doc, $parent, 'Anagrafica');
        if ($party->name !== null && Italian::latin($party->name) !== '') {
            self::text($doc, $a, 'Denominazione', $party->name);
        } else {
            self::text($doc, $a, 'Nome', (string) $party->firstName);
            self::text($doc, $a, 'Cognome', (string) $party->lastName);
        }
    }

    private static function address(DOMDocument $doc, DOMElement $parent, string $tag, Party $party): void
    {
        $s = self::child($doc, $parent, $tag);
        self::text($doc, $s, 'Indirizzo', $party->street);
        if ($party->streetNumber !== null && $party->streetNumber !== '') {
            self::text($doc, $s, 'NumeroCivico', $party->streetNumber);
        }
        self::text($doc, $s, 'CAP', $party->zip);
        self::text($doc, $s, 'Comune', $party->city);
        if ($party->country === 'IT' && $party->province !== null) {
            self::text($doc, $s, 'Provincia', $party->province);
        }
        self::text($doc, $s, 'Nazione', $party->country);
    }

    private static function child(DOMDocument $doc, DOMElement $parent, string $name): DOMElement
    {
        $el = $doc->createElement($name);
        $parent->appendChild($el);

        return $el;
    }

    private static function text(DOMDocument $doc, DOMElement $parent, string $name, string $value): void
    {
        $el = $doc->createElement($name);
        $el->appendChild($doc->createTextNode(Italian::latin($value)));
        $parent->appendChild($el);
    }
}
