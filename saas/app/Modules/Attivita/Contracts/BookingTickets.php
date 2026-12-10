<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

use App\Modules\Documenti\Contracts\QrCode;

/**
 * Biglietto QR di una prenotazione a una data (dal plugin, biglietto QR degli eventi): il codice contiene solo
 * l'identificativo della prenotazione e una firma che non si indovina (HMAC con la chiave dell'applicazione). Chi lo
 * scansiona, anche con una firma sbagliata, non vede nulla: il codice si legge solo dalla segreteria, con l'accesso.
 */
final class BookingTickets
{
    private const PREFIX = 'AS1-';

    /** Il testo del codice di una prenotazione. */
    public static function code(string $bookingId): string
    {
        return self::PREFIX.$bookingId.'-'.self::signature($bookingId);
    }

    /** Il QR del biglietto, in SVG. */
    public static function svg(string $bookingId): string
    {
        return QrCode::svg(self::code($bookingId), 4, 'Biglietto QR della prenotazione');
    }

    /** L'identificativo della prenotazione se il codice è valido (anche se letto con spazi intorno), altrimenti null. */
    public static function bookingOf(string $code): ?string
    {
        $code = trim($code);
        if (preg_match('/^AS1-([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})-([0-9a-f]{20})$/', $code, $m) !== 1) {
            return null;
        }

        return hash_equals(self::signature($m[1]), $m[2]) ? $m[1] : null;
    }

    private static function signature(string $bookingId): string
    {
        $key = config('app.key');

        return substr(hash_hmac('sha256', 'ticket|'.$bookingId, is_string($key) ? $key : ''), 0, 20);
    }
}
