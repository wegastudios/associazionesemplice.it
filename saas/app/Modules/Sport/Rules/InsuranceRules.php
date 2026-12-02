<?php

declare(strict_types=1);

namespace App\Modules\Sport\Rules;

use DateTimeImmutable;

/**
 * Copertura assicurativa dei volontari (dal plugin: Insurance::status_of). Stato a una data dato la polizza che copre di
 * più. La legge (D.Lgs. 117/2017, art. 18) chiede agli enti del Terzo settore di assicurare i volontari contro infortuni
 * e malattie connessi all'attività e per la responsabilità civile verso terzi: qui si tiene solo il registro delle polizze.
 */
final class InsuranceRules
{
    public const VALID = 'valid';

    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    public const NONE = 'none';

    /** Giorni di preavviso della scadenza. */
    public const SOON = 30;

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [self::VALID => 'In regola', self::EXPIRING => 'In scadenza', self::EXPIRED => 'Scaduta', self::NONE => 'Nessuna polizza'];
    }

    /**
     * Stato di copertura a una data, data la polizza con la fine più lontana (tra quelle già iniziate).
     *
     * @param  array{valid_from: string, valid_to: string}|null  $latest
     */
    public static function statusOf(?array $latest, string $today): string
    {
        if ($latest === null || $latest['valid_from'] > $today) {
            return self::NONE;
        }
        if ($latest['valid_to'] < $today) {
            return self::EXPIRED;
        }
        $soon = (new DateTimeImmutable($today))->modify('+'.self::SOON.' days')->format('Y-m-d');

        return $latest['valid_to'] <= $soon ? self::EXPIRING : self::VALID;
    }
}
