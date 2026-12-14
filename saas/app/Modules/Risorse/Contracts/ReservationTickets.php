<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Contracts;

use App\Modules\Documenti\Contracts\QrCode;

/**
 * QR d'ingresso di una prenotazione di una risorsa (dal plugin, entry_qr): come il biglietto degli eventi, il codice
 * contiene solo l'identificativo della prenotazione e una firma che non si indovina (HMAC con la chiave
 * dell'applicazione). Si legge solo dalla segreteria, con l'accesso, nella pagina «Ingresso».
 */
final class ReservationTickets
{
    private const PREFIX = 'AR1-';

    /** Il codice è di una prenotazione di risorsa? Solo dal prefisso: la firma la controlla reservationOf(). */
    public static function looksLike(string $code): bool
    {
        return str_starts_with(trim($code), self::PREFIX);
    }

    public static function code(string $reservationId): string
    {
        return self::PREFIX.$reservationId.'-'.self::signature($reservationId);
    }

    public static function svg(string $reservationId): string
    {
        return QrCode::svg(self::code($reservationId), 4, 'QR d\'ingresso della prenotazione');
    }

    /** L'identificativo della prenotazione se il codice è valido, altrimenti null. */
    public static function reservationOf(string $code): ?string
    {
        if (preg_match('/^AR1-([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})-([0-9a-f]{20})$/', trim($code), $m) !== 1) {
            return null;
        }

        return hash_equals(self::signature($m[1]), $m[2]) ? $m[1] : null;
    }

    private static function signature(string $reservationId): string
    {
        $key = config('app.key');

        return substr(hash_hmac('sha256', 'reservation|'.$reservationId, is_string($key) ? $key : ''), 0, 20);
    }
}
