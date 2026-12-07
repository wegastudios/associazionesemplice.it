<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Rules;

use App\Modules\Soci\Contracts\MemberType;
use DateTimeImmutable;

/** Regole pure delle convenzioni per i soci: quando sono valide, a chi spettano, categorie e indirizzi. Portate da ConventionRules del plugin. */
final class ConventionRules
{
    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_TYPES = 'types';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_ARCHIVED = 'archived';

    /** Giorni di preavviso per «convenzioni in scadenza». */
    public const EXPIRING_DAYS = 30;

    /** @return array<string, string> */
    public static function audiences(): array
    {
        return [self::AUDIENCE_ALL => 'Tutti i soci in regola', self::AUDIENCE_TYPES => 'Solo alcuni tipi di socio'];
    }

    public static function isAudience(string $v): bool
    {
        return isset(self::audiences()[$v]);
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_ACTIVE => 'In corso',
            self::STATUS_UPCOMING => 'Non ancora valida',
            self::STATUS_EXPIRED => 'Scaduta',
            self::STATUS_ARCHIVED => 'Archiviata',
        ];
    }

    /**
     * I tipi di socio veri, con il nome da mostrare.
     *
     * @return array<string, string> valore => etichetta
     */
    public static function memberTypes(): array
    {
        $out = [];
        foreach (MemberType::cases() as $t) {
            if ($t->isMember()) {
                $out[$t->value] = $t->label();
            }
        }

        return $out;
    }

    /**
     * Le categorie proposte (se ne possono aggiungere altre).
     *
     * @return list<string>
     */
    public static function defaultCategories(): array
    {
        return ['Sport e benessere', 'Cultura e tempo libero', 'Salute', 'Negozi e servizi', 'Ristorazione', 'Altro'];
    }

    /** Stato di una convenzione a una data. Date vuote = nessun limite. Giorni «Y-m-d», l'ultimo compreso. */
    public static function status(?string $from, ?string $to, bool $archived, string $today): string
    {
        if ($archived) {
            return self::STATUS_ARCHIVED;
        }
        if ($from !== null && $from !== '' && $from > $today) {
            return self::STATUS_UPCOMING;
        }
        if ($to !== null && $to !== '' && $to < $today) {
            return self::STATUS_EXPIRED;
        }

        return self::STATUS_ACTIVE;
    }

    /** Vale oggi (cioè si mostra ai soci)? */
    public static function isValidOn(?string $from, ?string $to, bool $archived, string $today): bool
    {
        return self::status($from, $to, $archived, $today) === self::STATUS_ACTIVE;
    }

    /** Controllo delle date inserite: il «dal» non può venire dopo il «al». Messaggio d'errore, null se vanno bene. */
    public static function checkPeriod(?string $from, ?string $to): ?string
    {
        foreach (['dal' => $from, 'al' => $to] as $label => $d) {
            if ($d !== null && $d !== '' && ! self::isDate($d)) {
                return 'La data «'.$label.'» non è valida.';
            }
        }
        if ($from !== null && $from !== '' && $to !== null && $to !== '' && $from > $to) {
            return 'La convenzione non può finire prima di iniziare.';
        }

        return null;
    }

    public static function isDate(string $d): bool
    {
        $x = DateTimeImmutable::createFromFormat('!Y-m-d', $d);

        return $x !== false && $x->format('Y-m-d') === $d;
    }

    /** Scade entro $days giorni (oggi compreso)? Solo se è valida oggi e ha una data di fine. */
    public static function isExpiring(?string $from, ?string $to, bool $archived, string $today, int $days = self::EXPIRING_DAYS): bool
    {
        if ($to === null || $to === '' || ! self::isValidOn($from, $to, $archived, $today)) {
            return false;
        }
        $limit = (new DateTimeImmutable($today))->modify('+'.max(0, $days).' days')->format('Y-m-d');

        return $to <= $limit;
    }

    /**
     * Tipi di socio scelti, ripuliti: solo tipi che sono soci veri, senza doppi.
     *
     * @param  array<mixed>  $types
     * @return list<string>
     */
    public static function cleanTypes(array $types): array
    {
        $given = array_map(static fn (mixed $t): string => is_string($t) ? trim($t) : '', $types);

        return array_values(array_intersect(array_keys(self::memberTypes()), $given));
    }

    /**
     * Una persona ha diritto alla convenzione? Serve essere un socio vero (non ospite né tutore) con la tessera valida oggi.
     * Con «solo alcuni tipi» serve anche che il suo tipo sia tra quelli scelti.
     *
     * @param  list<string>  $types  tipi scelti (usati solo con AUDIENCE_TYPES)
     */
    public static function isEntitled(string $audience, array $types, string $personType, bool $activeMember): bool
    {
        if (! $activeMember || ! isset(self::memberTypes()[$personType])) {
            return false;
        }
        if ($audience === self::AUDIENCE_TYPES) {
            return in_array($personType, self::cleanTypes($types), true);
        }

        return true;
    }

    /**
     * «tipi» salvati come testo («founder,ordinary») ⇄ elenco.
     *
     * @return list<string>
     */
    public static function typesFromString(string $csv): array
    {
        return self::cleanTypes(trim($csv) === '' ? [] : explode(',', $csv));
    }

    /** @param  array<mixed>  $types */
    public static function typesToString(array $types): string
    {
        return implode(',', self::cleanTypes($types));
    }

    /** Sito web: se manca lo schema si aggiunge https://; si accettano solo http e https, altrimenti vuoto. */
    public static function normalizeWebsite(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (! preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) {
            $url = 'https://'.ltrim($url, '/');
        }
        if (! preg_match('#^https?://[^\s/$.?\#][^\s]*$#i', $url)) {
            return '';
        }

        return mb_substr($url, 0, 255);
    }

    /**
     * Elenco di categorie scritto una per riga (o separato da virgole o punti e virgola): pulito e senza doppi.
     *
     * @return list<string>
     */
    public static function parseCategories(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;,]+/', $text) ?: [] as $c) {
            $c = mb_substr(trim((string) preg_replace('/\s+/', ' ', $c)), 0, 80);
            if ($c !== '' && ! in_array(mb_strtolower($c), array_map(mb_strtolower(...), $out), true)) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /**
     * Categorie salvate, poi quelle in uso, senza doppi (a parità di maiuscole).
     *
     * @param  list<string>  $saved
     * @param  list<string>  $used
     * @return list<string>
     */
    public static function mergeCategories(array $saved, array $used): array
    {
        $out = [];
        foreach (array_merge($saved, $used) as $c) {
            $c = trim($c);
            if ($c !== '' && ! in_array(mb_strtolower($c), array_map(mb_strtolower(...), $out), true)) {
                $out[] = $c;
            }
        }

        return $out;
    }
}
