<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Rules;

use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\Party;
use DateTimeImmutable;

/**
 * Controlli formali prima dell'invio. Restituiscono messaggi in italiano, uno per problema; lista vuota = si può
 * generare l'XML. Il controllo definitivo resta quello dello schema ufficiale (`Xml\SchemaValidator`) e dello SDI.
 * Fonte: specifiche tecniche FatturaPA 1.2.2 e controlli SDI (Agenzia delle Entrate). Da far controllare ai consulenti.
 */
final class InvoiceRules
{
    public const TYPES = ['TD01' => 'Fattura', 'TD04' => 'Nota di credito'];

    /** Regimi fiscali dello schema (RF03 non esiste). Quale spetta all'ente lo dice il suo consulente. */
    public const REGIMES = ['RF01', 'RF02', 'RF04', 'RF05', 'RF06', 'RF07', 'RF08', 'RF09', 'RF10', 'RF11', 'RF12', 'RF13', 'RF14', 'RF15', 'RF16', 'RF17', 'RF18', 'RF19', 'RF20'];

    /** Nature IVA ammesse. «N2», «N3» e «N6» generiche non si usano più dal 2021: servono i dettagli. */
    public const NATURES = ['N1', 'N2.1', 'N2.2', 'N3.1', 'N3.2', 'N3.3', 'N3.4', 'N3.5', 'N3.6', 'N4', 'N5', 'N6.1', 'N6.2', 'N6.3', 'N6.4', 'N6.5', 'N6.6', 'N6.7', 'N6.8', 'N6.9', 'N7'];

    public const PAYMENT_MODES = ['MP01', 'MP02', 'MP03', 'MP04', 'MP05', 'MP06', 'MP07', 'MP08', 'MP09', 'MP10', 'MP11', 'MP12', 'MP13', 'MP14', 'MP15', 'MP16', 'MP17', 'MP18', 'MP19', 'MP20', 'MP21', 'MP22', 'MP23'];

    /** @return list<string> */
    public static function validate(Invoice $inv, ?InvoiceLimits $limits = null): array
    {
        $e = [];
        if (! isset(self::TYPES[$inv->type])) {
            $e[] = 'Tipo di documento non gestito: usa fattura (TD01) o nota di credito (TD04).';
        }
        if ($inv->type === 'TD04' && ($inv->relatedNumber === null || $inv->relatedNumber === '' || ! self::isDate($inv->relatedDate))) {
            $e[] = 'La nota di credito deve indicare numero e data della fattura che corregge.';
        }
        if (! self::isDate($inv->date)) {
            $e[] = 'La data della fattura non è valida.';
        }
        $number = Italian::latin($inv->number);
        if ($number === '' || strlen($number) > 20 || preg_match('/\d/', $number) !== 1) {
            $e[] = 'Il numero della fattura deve avere al massimo 20 caratteri e almeno una cifra.';
        }

        return array_merge(
            $e,
            self::seller($inv),
            self::buyer($inv->buyer),
            self::recipient($inv),
            self::lines($inv, $limits),
            self::stampAndPayment($inv, $limits),
        );
    }

    /** @return list<string> */
    private static function seller(Invoice $inv): array
    {
        $s = $inv->seller;
        $e = self::address($s, 'Cedente');
        if ($s->vatId === null || ! Italian::vatIdValid($s->vatId)) {
            $e[] = 'Cedente: la partita IVA è obbligatoria e deve essere valida (11 cifre). Senza partita IVA l\'ente non può emettere fatture elettroniche.';
        }
        if ($s->fiscalCode !== null && $s->fiscalCode !== '' && ! Italian::fiscalCodeShape($s->fiscalCode)) {
            $e[] = 'Cedente: il codice fiscale non ha la forma giusta.';
        }
        if (! in_array($inv->sellerRegime, self::REGIMES, true)) {
            $e[] = 'Cedente: il regime fiscale non è valido.';
        }
        if ($s->country !== 'IT') {
            $e[] = 'Cedente: la sede deve essere in Italia.';
        }

        return $e;
    }

    /** @return list<string> */
    private static function buyer(Party $b): array
    {
        $e = self::address($b, 'Cliente');
        $italian = $b->country === 'IT';
        $hasVat = $b->vatId !== null && $b->vatId !== '';
        $hasCf = $b->fiscalCode !== null && $b->fiscalCode !== '';
        if ($italian && ! $hasVat && ! $hasCf) {
            $e[] = 'Cliente: serve la partita IVA o il codice fiscale.';
        }
        if ($italian && $hasVat && ! Italian::vatIdValid((string) $b->vatId)) {
            $e[] = 'Cliente: la partita IVA non è valida.';
        }
        if ($hasCf && ! Italian::fiscalCodeShape((string) $b->fiscalCode)) {
            $e[] = 'Cliente: il codice fiscale non ha la forma giusta.';
        }
        if (! $italian && ! $hasVat) {
            $e[] = 'Cliente estero: serve il numero di identificazione fiscale.';
        }

        return $e;
    }

    /** @return list<string> */
    private static function address(Party $p, string $who): array
    {
        $e = [];
        $name = Italian::latin($p->name ?? '');
        $first = Italian::latin($p->firstName ?? '');
        $last = Italian::latin($p->lastName ?? '');
        if ($name === '' && ($first === '' || $last === '')) {
            $e[] = $who.': servono la denominazione oppure nome e cognome.';
        }
        if ($name !== '' && ($first !== '' || $last !== '')) {
            $e[] = $who.': indica la denominazione oppure nome e cognome, non entrambi.';
        }
        if (strlen($name) > 80 || strlen($first) > 60 || strlen($last) > 60) {
            $e[] = $who.': nome o denominazione troppo lunghi (80 caratteri la denominazione, 60 nome e cognome).';
        }
        $street = Italian::latin($p->street);
        if ($street === '' || strlen($street) > 60) {
            $e[] = $who.': l\'indirizzo è obbligatorio, al massimo 60 caratteri.';
        }
        $city = Italian::latin($p->city);
        if ($city === '' || strlen($city) > 60) {
            $e[] = $who.': il comune è obbligatorio, al massimo 60 caratteri.';
        }
        if (preg_match('/^[A-Z]{2}$/', $p->country) !== 1) {
            $e[] = $who.': la nazione va indicata con due lettere (IT).';
        }
        if ($p->country === 'IT') {
            if (preg_match('/^\d{5}$/', $p->zip) !== 1) {
                $e[] = $who.': il CAP deve avere 5 cifre.';
            }
            if ($p->province === null || preg_match('/^[A-Z]{2}$/', $p->province) !== 1) {
                $e[] = $who.': la provincia va indicata con due lettere maiuscole.';
            }
        } elseif ($p->zip !== '00000') {
            $e[] = $who.': per l\'estero il CAP è «00000».';
        }

        return $e;
    }

    /** @return list<string> */
    private static function recipient(Invoice $inv): array
    {
        $code = $inv->recipientCode;
        $pec = $inv->recipientPec;
        if (preg_match('/^[A-Z0-9]{7}$/', $code) !== 1) {
            return ['Codice destinatario: 7 caratteri maiuscoli o cifre («0000000» se il cliente usa la PEC o il cassetto fiscale).'];
        }
        $e = [];
        if ($inv->buyer->country !== 'IT' && $code !== 'XXXXXXX') {
            $e[] = 'Cliente estero: il codice destinatario è «XXXXXXX».';
        }
        if ($inv->buyer->country === 'IT' && $code === 'XXXXXXX') {
            $e[] = 'Il codice «XXXXXXX» è solo per i clienti esteri.';
        }
        if ($pec !== null && $pec !== '' && filter_var($pec, FILTER_VALIDATE_EMAIL) === false) {
            $e[] = 'La PEC del destinatario non è valida.';
        }

        return $e;
    }

    /** @return list<string> */
    private static function lines(Invoice $inv, ?InvoiceLimits $limits): array
    {
        if ($inv->lines === []) {
            return ['La fattura deve avere almeno una riga.'];
        }
        $e = [];
        foreach ($inv->lines as $i => $l) {
            $n = 'Riga '.($i + 1).': ';
            $desc = Italian::latin($l->description);
            if ($desc === '' || strlen($desc) > 1000) {
                $e[] = $n.'la descrizione è obbligatoria, al massimo 1000 caratteri.';
            }
            if ($l->quantityMilli <= 0) {
                $e[] = $n.'la quantità deve essere maggiore di zero.';
            }
            if ($l->unitPriceCents < 0) {
                $e[] = $n.'il prezzo non può essere negativo (per uno storno si usa la nota di credito).';
            }
            if ($l->vatRate < 0 || $l->vatRate > 100) {
                $e[] = $n.'l\'aliquota IVA non è valida.';
            } elseif ($l->vatRate === 0 && $l->nature === null) {
                $e[] = $n.'con IVA allo 0% serve la natura (esente, non imponibile, fuori campo…).';
            } elseif ($l->vatRate > 0 && $l->nature !== null) {
                $e[] = $n.'con aliquota maggiore di zero la natura non va indicata.';
            }
            if ($l->nature !== null && ! in_array($l->nature, $limits->natures ?? self::NATURES, true)) {
                $e[] = $n.'la natura «'.$l->nature.'» non è valida (le generiche N2, N3 e N6 non si usano più).';
            }
            if ($l->legalReference !== null && strlen(Italian::latin($l->legalReference)) > 100) {
                $e[] = $n.'il riferimento normativo è troppo lungo (100 caratteri).';
            }
        }
        if ($e === [] && InvoiceTotals::total($inv) <= 0) {
            $e[] = 'Il totale della fattura deve essere maggiore di zero.';
        }
        if ($inv->sellerRegime === 'RF19') {
            foreach ($inv->lines as $l) {
                if ($l->vatRate !== 0 || $l->nature !== 'N2.2') {
                    $e[] = 'Regime forfettario (RF19): le righe sono senza IVA con natura N2.2.';
                    break;
                }
            }
        }
        foreach ($inv->notes as $note) {
            if (strlen(Italian::latin($note)) > 200) {
                $e[] = 'Ogni causale può avere al massimo 200 caratteri.';
            }
        }

        return $e;
    }

    /** @return list<string> */
    private static function stampAndPayment(Invoice $inv, ?InvoiceLimits $limits): array
    {
        $e = [];
        $required = InvoiceTotals::stampRequired($inv, $limits);
        $threshold = InvoiceLimits::euro($limits->stampThreshold ?? InvoiceTotals::STAMP_THRESHOLD_CENTS);
        if ($required && ! $inv->stampDuty) {
            $e[] = 'Le righe senza IVA superano '.$threshold.' €: la marca da bollo da '.InvoiceLimits::euro($limits->stampAmount ?? InvoiceTotals::STAMP_CENTS).' € è dovuta.';
        }
        if (! $required && $inv->stampDuty) {
            $e[] = 'Il bollo è indicato ma le righe senza IVA non superano '.$threshold.' €.';
        }
        $p = $inv->payment;
        if ($p !== null) {
            if (! in_array($p->mode, self::PAYMENT_MODES, true)) {
                $e[] = 'Modalità di pagamento non valida.';
            }
            if ($p->iban !== null && $p->iban !== '' && preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $p->iban) !== 1) {
                $e[] = 'L\'IBAN non ha la forma giusta.';
            }
            if ($p->dueDate !== null && ! self::isDate($p->dueDate)) {
                $e[] = 'La scadenza del pagamento non è una data valida.';
            }
        }

        return $e;
    }

    private static function isDate(?string $d): bool
    {
        if ($d === null) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);

        return $dt !== false && $dt->format('Y-m-d') === $d;
    }
}
