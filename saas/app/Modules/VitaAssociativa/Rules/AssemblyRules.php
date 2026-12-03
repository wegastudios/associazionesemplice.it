<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Rules;

use DateTimeImmutable;

/**
 * Regole pure delle assemblee dei soci: convocazione, numero legale, deleghe (dal plugin, AssemblyRules).
 * I numeri di partenza sono quelli del codice civile e del Codice del Terzo settore; lo statuto dell'ente può prevedere
 * altro, per questo il numero legale si scrive assemblea per assemblea.
 */
final class AssemblyRules
{
    public const ORDINARY = 'ordinary';

    public const EXTRAORDINARY = 'extraordinary';

    public const DRAFT = 'draft';

    public const CONVENED = 'convened';

    public const HELD = 'held';

    public const CANCELLED = 'cancelled';

    /** Giorni di preavviso della convocazione sotto i quali si avvisa la segreteria (art. 20 c.c.: almeno otto giorni). */
    public const MIN_NOTICE_DAYS = 8;

    /** Soglia di soci tra «fino a tre deleghe» e «fino a cinque» (art. 24 c. 3 Codice del Terzo settore). */
    public const LARGE_ASSOCIATION = 500;

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return [self::ORDINARY => 'Assemblea ordinaria', self::EXTRAORDINARY => 'Assemblea straordinaria'];
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [self::DRAFT => 'Bozza', self::CONVENED => 'Convocata', self::HELD => 'Svolta', self::CANCELLED => 'Annullata'];
    }

    /**
     * Numero legale di partenza: [prima convocazione, seconda convocazione] in percentuale degli aventi diritto.
     *
     * @return array{0: int, 1: int}
     */
    public static function defaultQuorum(string $kind): array
    {
        return $kind === self::EXTRAORDINARY ? [75, 50] : [50, 0];
    }

    /** Percentuale valida (0–100). */
    public static function cleanPercent(int $v): int
    {
        return max(0, min(100, $v));
    }

    /**
     * Quanti soci servono per il numero legale. Il 50% vale «metà più uno»; le altre percentuali valgono «almeno» quella
     * parte, arrotondata per eccesso. Zero percento: nessun minimo.
     */
    public static function required(int $eligible, int $percent): int
    {
        $percent = self::cleanPercent($percent);
        if ($eligible <= 0 || $percent === 0) {
            return 0;
        }
        if ($percent === 50) {
            return intdiv($eligible, 2) + 1;
        }

        return (int) ceil($eligible * $percent / 100);
    }

    /**
     * Il numero legale c'è? Contano i presenti e le deleghe dei presenti (una delega di chi non c'è non conta).
     *
     * @return array{counted: int, required: int, reached: bool}
     */
    public static function quorum(int $eligible, int $present, int $proxiesOfPresent, int $percent): array
    {
        $counted = max(0, $present) + max(0, $proxiesOfPresent);
        $required = self::required($eligible, $percent);

        return ['counted' => $counted, 'required' => $required, 'reached' => $counted >= $required];
    }

    /** Quante deleghe può avere al massimo un socio: tre fino a 499 soci, cinque da 500 (art. 24 c. 3 CTS). */
    public static function maxProxies(int $eligible): int
    {
        return $eligible >= self::LARGE_ASSOCIATION ? 5 : 3;
    }

    /**
     * Si può registrare questa delega? Restituisce il motivo del rifiuto, vuoto se va bene.
     *
     * @param  list<int|string>  $delegatorsOfDelegate  chi ha già delegato lo stesso socio
     * @param  list<int|string>  $delegators  chi ha già delegato qualcuno (compreso chi sta delegando)
     * @param  list<int|string>  $delegates  chi ha già ricevuto una delega
     */
    public static function proxyRefusal(int|string $delegator, int|string $delegate, bool $delegatorEligible, bool $delegateEligible, array $delegatorsOfDelegate, array $delegators, array $delegates, int $max, bool $memberView = false): string
    {
        // Dal lato soci non si dice com'è messo l'altro socio (iscritto, già delegante, già al massimo).
        $neutral = 'Non puoi scegliere questo socio come delegato: scegline un altro.';
        if ($delegator === $delegate) {
            return 'Non si può delegare sé stessi.';
        }
        if (! $delegatorEligible) {
            return 'Chi delega deve essere un socio in regola.';
        }
        if (! $delegateEligible) {
            return $memberView ? $neutral : 'La delega si dà a un altro socio in regola, non a chi non ha diritto di voto.';
        }
        if (in_array($delegator, $delegates, true)) {
            return 'Questo socio ha già ricevuto deleghe: non può a sua volta delegare.';
        }
        if (in_array($delegate, $delegators, true)) {
            return $memberView ? $neutral : 'Il socio scelto ha già delegato qualcun altro: scegline un altro.';
        }
        if (in_array($delegator, $delegators, true)) {
            return 'Questo socio ha già dato una delega per questa assemblea: revocala prima.';
        }
        if (count(array_diff($delegatorsOfDelegate, [$delegator])) >= $max) {
            return $memberView ? $neutral : 'Il socio scelto ha già '.$max.' deleghe, che è il massimo.';
        }

        return '';
    }

    /** Si può cambiare lo stato così? */
    public static function canMove(string $from, string $to): bool
    {
        $map = [
            self::DRAFT => [self::CONVENED, self::CANCELLED],
            self::CONVENED => [self::HELD, self::CANCELLED, self::DRAFT],
            self::HELD => [],
            self::CANCELLED => [self::DRAFT],
        ];

        return in_array($to, $map[$from] ?? [], true);
    }

    /** Giorni tra la convocazione e la prima convocazione (date «Y-m-d»); negativo se la convocazione è dopo. */
    public static function noticeDays(string $convenedOn, string $firstCallDate): int
    {
        $a = DateTimeImmutable::createFromFormat('!Y-m-d', $convenedOn);
        $b = DateTimeImmutable::createFromFormat('!Y-m-d', $firstCallDate);

        return $a && $b ? (int) $a->diff($b)->format('%r%a') : 0;
    }

    /** Avviso se la convocazione è troppo a ridosso della riunione, vuoto se va bene. */
    public static function noticeWarning(int $days): string
    {
        return $days < self::MIN_NOTICE_DAYS ? 'La prima convocazione è fra meno di '.self::MIN_NOTICE_DAYS.' giorni: controlla che il preavviso previsto dallo statuto sia rispettato.' : '';
    }

    /** Una seconda convocazione ha senso solo dopo la prima. Restituisce il messaggio d'errore, o null. */
    public static function checkCalls(string $first, string $second): ?string
    {
        if ($second === '') {
            return null;
        }

        return $second > $first ? null : 'La seconda convocazione deve venire dopo la prima.';
    }

    /** Il numero legale che vale per la convocazione in cui si svolge l'assemblea (1 = prima, 2 = seconda). */
    public static function percentForCall(int $call, int $first, int $second): int
    {
        return $call === 2 ? self::cleanPercent($second) : self::cleanPercent($first);
    }

    /**
     * La riga di testo con cui il verbale ricorda presenze e numero legale.
     *
     * @param  array{counted: int, required: int, reached: bool}  $quorum
     */
    public static function summaryLine(int $eligible, int $present, int $proxies, array $quorum, int $call): string
    {
        return 'Aventi diritto al voto: '.$eligible.'. Presenti: '.$present.', rappresentati per delega: '.$proxies.'. In '.($call === 2 ? 'seconda' : 'prima')
            .' convocazione '.($quorum['required'] > 0 ? 'servivano '.$quorum['required'].' soci' : 'non era richiesto un numero minimo')
            .': l\'assemblea '.($quorum['reached'] ? 'è validamente costituita' : 'non raggiunge il numero legale').'.';
    }
}
