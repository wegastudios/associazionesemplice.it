<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Rules;

use InvalidArgumentException;

/**
 * Regole pure delle votazioni e dei sondaggi: finestra di voto, chi può votare, scelte valide, schede e conteggio
 * (dal plugin, PollRules). Nel voto segreto non si salva nessuna scheda con la persona: restano solo i contatori.
 */
final class PollRules
{
    public const UPCOMING = 'upcoming';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const MIN_OPTIONS = 2;

    public const MAX_OPTIONS = 20;

    public const AUDIENCE_MEMBERS = 'members';

    public const AUDIENCE_ACTIVITY = 'activity';

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return ['vote' => 'Votazione', 'poll' => 'Sondaggio'];
    }

    /** @return array<string, string> */
    public static function audiences(): array
    {
        return [self::AUDIENCE_MEMBERS => 'Tutti i soci in regola', self::AUDIENCE_ACTIVITY => 'Gli iscritti a un\'attività'];
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [self::UPCOMING => 'Non ancora aperta', self::OPEN => 'Aperta', self::CLOSED => 'Chiusa'];
    }

    /** La finestra di voto: aperta da `opensAt` (compreso) a `closesAt` (escluso). Date «Y-m-d H:i:s». */
    public static function status(string $opensAt, string $closesAt, string $now): string
    {
        if ($now < $opensAt) {
            return self::UPCOMING;
        }

        return $now < $closesAt ? self::OPEN : self::CLOSED;
    }

    /** Data e ora da un campo «datetime-local» (o da «Y-m-d H:i[:s]») a «Y-m-d H:i:00». Null se non valida. */
    public static function parseLocal(string $v): ?string
    {
        $v = trim(str_replace('T', ' ', $v));
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(:\d{2})?$/', $v, $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59) {
            return null;
        }

        return $m[1].'-'.$m[2].'-'.$m[3].' '.$m[4].':'.$m[5].':00';
    }

    /** Il valore per un campo «datetime-local». */
    public static function toLocal(string $dt): string
    {
        return $dt === '' ? '' : str_replace(' ', 'T', substr($dt, 0, 16));
    }

    /** Messaggio d'errore se la chiusura non viene dopo l'apertura, altrimenti null. */
    public static function checkWindow(string $opensAt, string $closesAt): ?string
    {
        return $closesAt > $opensAt ? null : 'La chiusura deve venire dopo l\'apertura.';
    }

    /**
     * Le opzioni scritte nel modulo: senza vuoti né doppioni.
     *
     * @param  list<string>  $raw
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeOptions(array $raw): array
    {
        $out = [];
        $seen = [];
        foreach ($raw as $label) {
            $label = mb_substr(trim((string) preg_replace('/\s+/', ' ', $label)), 0, 190);
            $key = mb_strtolower($label);
            if ($label === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $label;
        }
        if (count($out) < self::MIN_OPTIONS) {
            throw new InvalidArgumentException('Servono almeno due opzioni di risposta.');
        }
        if (count($out) > self::MAX_OPTIONS) {
            throw new InvalidArgumentException('Al massimo '.self::MAX_OPTIONS.' opzioni di risposta.');
        }

        return $out;
    }

    /**
     * Può votare? Solo i soci veri (non tutori né ospiti), in regola con la tessera, non sospesi né usciti, e rientranti
     * tra chi ha diritto al voto (tutti i soci, oppure gli iscritti dell'attività).
     */
    public static function isEligible(bool $isMemberType, bool $activeMember, bool $inAudience, bool $votingRight = true): bool
    {
        return $isMemberType && $activeMember && $inAudience && $votingRight;
    }

    /** Motivo per cui non si può votare ora, '' se si può. */
    public static function cannotVoteReason(string $status, bool $eligible, bool $already): string
    {
        if ($status === self::UPCOMING) {
            return 'La votazione non è ancora aperta.';
        }
        if ($status === self::CLOSED) {
            return 'La votazione è chiusa.';
        }
        if (! $eligible) {
            return 'Non hai diritto di voto in questa votazione.';
        }

        return $already ? 'Hai già votato.' : '';
    }

    /**
     * Controlla le scelte fatte e le riduce a numeri senza doppioni.
     *
     * @param  list<int|string>  $chosen
     * @param  list<int|string>  $validIds
     * @return list<int|string>
     *
     * @throws InvalidArgumentException
     */
    public static function checkChoices(bool $multiple, int $maxChoices, array $chosen, array $validIds): array
    {
        $chosen = array_values(array_unique(array_filter($chosen)));
        if ($chosen === []) {
            throw new InvalidArgumentException('Scegli una risposta.');
        }
        foreach ($chosen as $id) {
            if (! in_array($id, $validIds, true)) {
                throw new InvalidArgumentException('La risposta scelta non è tra quelle della votazione.');
            }
        }
        if (! $multiple && count($chosen) > 1) {
            throw new InvalidArgumentException('In questa votazione si sceglie una sola risposta.');
        }
        if ($multiple && $maxChoices > 0 && count($chosen) > $maxChoices) {
            throw new InvalidArgumentException('Puoi scegliere al massimo '.$maxChoices.' risposte.');
        }

        return $chosen;
    }

    /**
     * Le schede da salvare per un voto PALESE. Nel voto segreto nessuna scheda: restano solo i contatori delle opzioni e
     * l'elenco di chi ha votato, senza legame tra le due cose.
     *
     * @param  list<int|string>  $optionIds
     * @return list<array{poll_id: int|string, option_id: int|string, person_id: int|string}>
     */
    public static function ballotRows(int|string $pollId, bool $secret, int|string $personId, array $optionIds): array
    {
        if ($secret) {
            return [];
        }

        return array_map(static fn (int|string $oid): array => ['poll_id' => $pollId, 'option_id' => $oid, 'person_id' => $personId], $optionIds);
    }

    /**
     * Conta le scelte per opzione.
     *
     * @param  list<int|string>  $optionIds  tutte le opzioni, nell'ordine di visualizzazione
     * @param  list<int|string>  $votes  una voce per ogni scelta registrata (l'opzione scelta)
     * @return array<int|string, int> opzione => voti (anche zero)
     */
    public static function tally(array $optionIds, array $votes): array
    {
        $out = [];
        foreach ($optionIds as $id) {
            $out[$id] = 0;
        }
        foreach ($votes as $v) {
            if (isset($out[$v])) {
                $out[$v]++;
            }
        }

        return $out;
    }

    /** Percentuale intera (arrotondata) di `$part` su `$total`; 0 se non ci sono voti. */
    public static function percent(int $part, int $total): int
    {
        return $total > 0 ? (int) round($part * 100 / $total) : 0;
    }

    /**
     * Le opzioni che hanno preso più voti (più di una se pari). Vuoto se nessuno ha votato.
     *
     * @param  array<int|string, int>  $tally
     * @return list<int|string>
     */
    public static function winners(array $tally): array
    {
        $max = $tally === [] ? 0 : max($tally);

        return $max > 0 ? array_keys(array_filter($tally, static fn (int $n): bool => $n === $max)) : [];
    }

    /** Chi vede i risultati: la segreteria sempre; i soci solo a votazione chiusa e se la segreteria ha scelto di mostrarli. */
    public static function resultsVisible(bool $isStaff, bool $showToMembers, string $status): bool
    {
        return $isStaff || ($showToMembers && $status === self::CLOSED);
    }
}
