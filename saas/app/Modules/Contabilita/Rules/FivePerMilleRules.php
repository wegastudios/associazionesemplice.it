<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole pure del 5 per mille (dal plugin, FivePerMille): scadenza del rendiconto sull'utilizzo, stato, avvisi, testo del
 * messaggio per i soci.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accendere (regola di legge scritta dalle norme). Fonte: D.P.C.M. 23 luglio
 * 2020, art. 16 (G.U. n. 231 del 17/9/2020, testo originario):
 *  - comma 1: rendiconto e relazione illustrativa si redigono entro un anno dalla ricezione delle somme;
 *  - comma 2: si trasmettono all'amministrazione entro trenta giorni dalla data ultima per la compilazione;
 *  - comma 3: sotto i 20.000 euro non si trasmettono (salvo richiesta), ma si redigono e si conservano per 10 anni;
 *  - comma 5: tutti pubblicano sul proprio sito importi e rendiconto entro trenta giorni dalla scadenza del comma 2, e lo
 *    comunicano all'amministrazione entro i sette giorni successivi;
 *  - comma 6: senza pubblicazione, diffida di 30 giorni e poi sanzione del 25% del contributo;
 *  - comma 4: le somme non pagano la pubblicità delle campagne per il 5 per mille.
 * Valori di partenza: l'ente li cambia dalle Regole fiscali (ContabilitaFiscalRules, titolare 9/12/2026); qui si passano.
 * L'anno di imposta (quello delle dichiarazioni che hanno scelto l'ente) è diverso dall'anno dell'accredito.
 *
 * @phpstan-type Row array{received_on: string, reported_on: string|null, amount_cents: int}
 */
final class FivePerMilleRules
{
    public const OPEN = 'open';

    public const DUE_SOON = 'due_soon';

    public const OVERDUE = 'overdue';

    public const REPORTED = 'reported';

    /** Giorni prima della scadenza in cui il rendiconto risulta «in scadenza». */
    public const SOON_DAYS = 60;

    /** Mesi dall'accredito per redigere il rendiconto (art. 16, c. 1). */
    public const REPORT_MONTHS = 12;

    /** Da questa soglia il rendiconto va anche trasmesso all'amministrazione (art. 16, c. 3). */
    public const SEND_THRESHOLD_CENTS = 2_000_000;

    /** Giorni dopo la scadenza della redazione per trasmettere (art. 16, c. 2). */
    public const SEND_DAYS = 30;

    /** Giorni dopo la scadenza della trasmissione per pubblicare sul sito (art. 16, c. 5), e poi per comunicarlo. */
    public const PUBLISH_DAYS = 30;

    public const NOTIFY_DAYS = 7;

    /** Anni di conservazione del rendiconto (art. 16, c. 3). */
    public const KEEP_YEARS = 10;

    public const FIRST_YEAR = 2006;

    public const DEFAULT_TEXT = 'Nella dichiarazione dei redditi puoi destinare il 5 per mille a {associazione}: non costa nulla e per noi vale molto. Firma nel riquadro «Sostegno degli enti del Terzo settore» e scrivi il codice fiscale {codice_fiscale}.';

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [self::OPEN => 'In corso', self::DUE_SOON => 'Rendiconto in scadenza', self::OVERDUE => 'Rendiconto scaduto', self::REPORTED => 'Rendicontato'];
    }

    /** Entro quando va redatto il rendiconto: un anno dall'accredito. */
    public static function dueDate(string $receivedOn, int $months = self::REPORT_MONTHS): string
    {
        return (new DateTimeImmutable($receivedOn))->modify('+'.$months.' months')->format('Y-m-d');
    }

    /** Entro quando va trasmesso (se dovuto): 30 giorni dopo la scadenza della redazione. */
    public static function sendDate(string $receivedOn, int $months = self::REPORT_MONTHS, int $sendDays = self::SEND_DAYS): string
    {
        return (new DateTimeImmutable(self::dueDate($receivedOn, $months)))->modify('+'.$sendDays.' days')->format('Y-m-d');
    }

    /** Entro quando va pubblicato sul sito (per tutti): 30 giorni dopo la scadenza della trasmissione. */
    public static function publishDate(string $receivedOn, int $months = self::REPORT_MONTHS, int $sendDays = self::SEND_DAYS, int $publishDays = self::PUBLISH_DAYS): string
    {
        return (new DateTimeImmutable(self::sendDate($receivedOn, $months, $sendDays)))->modify('+'.$publishDays.' days')->format('Y-m-d');
    }

    /** Il rendiconto va trasmesso all'amministrazione (contributo di almeno 20.000 euro). */
    public static function mustSend(int $amountCents, int $thresholdCents = self::SEND_THRESHOLD_CENTS): bool
    {
        return $amountCents >= $thresholdCents;
    }

    /** @param Row $row */
    public static function status(array $row, string $today, int $months = self::REPORT_MONTHS): string
    {
        if ($row['reported_on'] !== null && $row['reported_on'] !== '') {
            return self::REPORTED;
        }
        $due = self::dueDate($row['received_on'], $months);
        if ($due < $today) {
            return self::OVERDUE;
        }
        $soon = (new DateTimeImmutable($today))->modify('+'.self::SOON_DAYS.' days')->format('Y-m-d');

        return $due <= $soon ? self::DUE_SOON : self::OPEN;
    }

    /** Anno di imposta ammesso: dal 2006 all'anno prossimo. */
    public static function validYear(int $year, string $today): bool
    {
        return $year >= self::FIRST_YEAR && $year <= (int) substr($today, 0, 4) + 1;
    }

    /** Il messaggio per i soci, con il nome e il codice fiscale dell'associazione (testo vuoto = quello standard). */
    public static function text(?string $custom, string $name, string $taxCode): string
    {
        $t = trim($custom ?? '');

        return strtr($t === '' ? self::DEFAULT_TEXT : $t, [
            '{associazione}' => trim($name) === '' ? 'la nostra associazione' : trim($name),
            '{codice_fiscale}' => trim($taxCode),
        ]);
    }
}
