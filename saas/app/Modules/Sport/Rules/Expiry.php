<?php

declare(strict_types=1);

namespace App\Modules\Sport\Rules;

use DateTimeImmutable;

/**
 * Scadenze con preavviso (affiliazioni e tessere degli enti): stato a una data. Regole del plugin (ExpiryRules), copiate
 * nel modulo perché le regole non si condividono tra moduli. Una scadenza facoltativa vuota non scade mai.
 */
final class Expiry
{
    public const VALID = 'valid';

    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    public const DEFAULT_WARN = 30;

    public static function isDate(string $value): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    /** 2026-03-09 → 09/03/2026. */
    public static function itDate(string $ymd): string
    {
        return self::isDate($ymd) ? substr($ymd, 8, 2).'/'.substr($ymd, 5, 2).'/'.substr($ymd, 0, 4) : $ymd;
    }

    public static function daysLeft(string $expiresOn, string $today): int
    {
        return (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($expiresOn))->format('%r%a');
    }

    /** Valido fino al giorno di scadenza compreso; in scadenza negli ultimi $warn giorni; senza data: in regola. */
    public static function status(?string $expiresOn, string $today, int $warn = self::DEFAULT_WARN): string
    {
        if ($expiresOn === null || $expiresOn === '') {
            return self::VALID;
        }
        $left = self::daysLeft($expiresOn, $today);
        if ($left < 0) {
            return self::EXPIRED;
        }

        return $left <= $warn ? self::EXPIRING : self::VALID;
    }

    public static function label(string $status): string
    {
        return [self::VALID => 'In regola', self::EXPIRING => 'In scadenza', self::EXPIRED => 'Scaduta'][$status] ?? $status;
    }
}
