<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Contracts;

use App\Modules\AreaSoci\Wallet\PlatformAppleCertificate;
use RuntimeException;

/**
 * Per saas:health: il certificato di Apple Wallet della piattaforma, se c'è, si legge ed è lontano dalla scadenza.
 * Senza certificato configurato (funzione spenta) non segnala nulla. È sempre un avviso, mai un blocco del rilascio.
 */
final class WalletCertificateHealth
{
    /** Giorni dalla scadenza sotto i quali saas:health avvisa. */
    public const WARN_DAYS = 30;

    public static function check(): void
    {
        $cert = app(PlatformAppleCertificate::class);
        if (! $cert->configured()) {
            return;
        }
        if (($problem = $cert->problem()) !== null) {
            throw new RuntimeException($problem);
        }
        $left = $cert->daysLeft();
        if ($left !== null && $left < 0) {
            throw new RuntimeException('il certificato di Apple Wallet è scaduto: i nuovi soci non possono aggiungere la tessera');
        }
        if ($left !== null && $left <= self::WARN_DAYS) {
            throw new RuntimeException(sprintf('il certificato di Apple Wallet scade tra %d giorni (%s)', $left, (string) $cert->expires()));
        }
    }
}
