<?php

declare(strict_types=1);

namespace App\Modules\Sport\Rules;

use App\Modules\Contabilita\Contracts\Money;
use InvalidArgumentException;

/**
 * Regole delle affiliazioni agli enti (CONI/RAS, UISP, CSEN, ACSI, AICS, altri): enti, stagione, controllo dei dati e
 * tesseramenti in blocco. Portate da AffiliationRules del plugin; logica pura. Il file per i portali degli enti e i
 * promemoria arrivano in un secondo momento.
 */
final class AffiliationRules
{
    public const OTHER = 'other';

    /** Giorni in più dopo la scadenza in cui si manda ancora il promemoria «scaduta». */
    public const EXPIRED_WINDOW = 30;

    /**
     * CONI / RAS e i 16 enti di promozione sportiva riconosciuti dal CONI (14 nazionali e 2 su base regionale), più «Altro ente».
     *
     * @return array<string, string>
     */
    public static function bodies(): array
    {
        return [
            'coni' => 'CONI / RAS', 'acsi' => 'ACSI', 'aics' => 'AICS', 'asc' => 'ASC', 'asi' => 'ASI', 'libertas' => 'CNS Libertas',
            'csain' => 'CSAIN', 'csen' => 'CSEN', 'csi' => 'CSI', 'endas' => 'ENDAS', 'msp' => 'MSP Italia', 'opes' => 'OPES', 'pgs' => 'PGS',
            'uisp' => 'UISP', 'usacli' => 'US ACLI', 'ussa' => 'USSA (Alto Adige)', 'vss' => 'VSS (Alto Adige)', self::OTHER => 'Altro ente',
        ];
    }

    public static function isBody(string $body): bool
    {
        return isset(self::bodies()[$body]);
    }

    /** Nome da mostrare: quello dell'elenco o, per «Altro ente», il nome scritto. */
    public static function bodyLabel(string $body, string $custom): string
    {
        if ($body === self::OTHER) {
            return trim($custom) !== '' ? trim($custom) : self::bodies()[self::OTHER];
        }

        return self::bodies()[$body] ?? $body;
    }

    /**
     * Stagione sportiva: «2026» o «2025/2026» (anche «2025-2026» e «2025/26»).
     *
     * @throws InvalidArgumentException
     */
    public static function season(string $s): string
    {
        $s = trim($s);
        if (preg_match('/^(\d{4})$/', $s, $m) === 1 && (int) $m[1] >= 1990 && (int) $m[1] <= 2100) {
            return $m[1];
        }
        if (preg_match('/^(\d{4})\s*[\/\-]\s*(\d{4}|\d{2})$/', $s, $m) === 1) {
            $a = (int) $m[1];
            $b = strlen($m[2]) === 2 ? (int) (substr($m[1], 0, 2).$m[2]) : (int) $m[2];
            if ($a >= 1990 && $a <= 2100 && $b === $a + 1) {
                return $a.'/'.$b;
            }
        }
        throw new InvalidArgumentException('Scrivi la stagione come 2026 oppure 2025/2026.');
    }

    /** Stagione proposta: da settembre in poi quella che inizia quest'anno («2025/2026» dal 1° settembre 2025), altrimenti quella in corso. */
    public static function defaultSeason(string $today): string
    {
        $y = (int) substr($today, 0, 4);
        $m = (int) substr($today, 5, 2);

        return $m >= 9 ? $y.'/'.($y + 1) : ($y - 1).'/'.$y;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{body: string, body_label: string}
     */
    private static function bodyFields(array $in): array
    {
        $body = self::text($in['body'] ?? '', 40);
        if (! self::isBody($body)) {
            throw new InvalidArgumentException("Scegli l'ente.");
        }
        $custom = self::text($in['body_label'] ?? '', 80);
        if ($body === self::OTHER && $custom === '') {
            throw new InvalidArgumentException("Scrivi il nome dell'ente.");
        }

        return ['body' => $body, 'body_label' => $body === self::OTHER ? $custom : ''];
    }

    private static function text(mixed $value, int $max): string
    {
        return mb_substr(trim(strip_tags(is_string($value) || is_numeric($value) ? (string) $value : '')), 0, $max);
    }

    private static function cost(mixed $value): ?int
    {
        $raw = trim(is_string($value) || is_numeric($value) ? (string) $value : '');
        if ($raw === '') {
            return null;
        }
        $cents = Money::parse($raw);
        if ($cents === null || $cents < 0) {
            throw new InvalidArgumentException('Il costo non è valido: scrivi un importo come 25,00.');
        }

        return $cents;
    }

    /** @param  array<string, mixed>  $in */
    private static function expiry(array $in): ?string
    {
        $e = self::text($in['expires_on'] ?? '', 10);
        if ($e === '') {
            return null;
        }
        if (! Expiry::isDate($e)) {
            throw new InvalidArgumentException('La data di scadenza non è valida.');
        }

        return $e;
    }

    /**
     * Controlla i dati dell'affiliazione dell'associazione all'ente.
     *
     * @param  array<string, mixed>  $in
     * @return array{body: string, body_label: string, code: string, disciplines: string, season: string, expires_on: string|null, cost_cents: int|null}
     *
     * @throws InvalidArgumentException
     */
    public static function cleanAffiliation(array $in): array
    {
        $d = self::bodyFields($in);
        $code = self::text($in['code'] ?? '', 60);
        if ($code === '') {
            throw new InvalidArgumentException('Scrivi il codice di affiliazione.');
        }

        return $d + [
            'code' => $code,
            'disciplines' => self::text($in['disciplines'] ?? '', 190),
            'season' => self::season(self::text($in['season'] ?? '', 20)),
            'expires_on' => self::expiry($in),
            'cost_cents' => self::cost($in['cost'] ?? ''),
        ];
    }

    /**
     * Controlla i dati del tesseramento di un socio all'ente.
     *
     * @param  array<string, mixed>  $in
     * @return array{body: string, body_label: string, card_number: string, card_type: string, season: string, issued_on: string|null, expires_on: string|null, cost_cents: int|null}
     *
     * @throws InvalidArgumentException
     */
    public static function cleanCard(array $in): array
    {
        $d = self::bodyFields($in);
        $issued = self::text($in['issued_on'] ?? '', 10);
        if ($issued !== '' && ! Expiry::isDate($issued)) {
            throw new InvalidArgumentException('La data della tessera non è valida.');
        }
        $expires = self::expiry($in);
        if ($issued !== '' && $expires !== null && $expires < $issued) {
            throw new InvalidArgumentException('La tessera non può scadere prima della sua data.');
        }

        return $d + [
            'card_number' => self::text($in['card_number'] ?? '', 60),
            'card_type' => self::text($in['card_type'] ?? '', 60),
            'season' => self::season(self::text($in['season'] ?? '', 20)),
            'issued_on' => $issued === '' ? null : $issued,
            'expires_on' => $expires,
            'cost_cents' => self::cost($in['cost'] ?? ''),
        ];
    }

    /**
     * Tesseramento in blocco: tra i candidati, chi non ha già una tessera dello stesso ente e stagione.
     *
     * @param  list<string>  $candidates
     * @param  list<string>  $already
     * @return list<string>
     */
    public static function newCardTargets(array $candidates, array $already): array
    {
        $have = array_flip($already);
        $out = [];
        foreach ($candidates as $id) {
            if ($id !== '' && ! isset($have[$id])) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    /** Promemoria di scadenza: tipo oppure vuoto. $prefix è «aff» (affiliazione) o «card» (tessera). */
    public static function reminderKind(string $prefix, string $status, int $daysLeft): string
    {
        if ($status === Expiry::EXPIRING) {
            return $prefix.'_soon';
        }
        if ($status === Expiry::EXPIRED && -$daysLeft <= self::EXPIRED_WINDOW) {
            return $prefix.'_expired';
        }

        return '';
    }
}
