<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

/** Stato di una fattura inviata, dalle notifiche dello SDI. Le righe in `final()` sono definitive. */
enum SdiState: string
{
    /** Consegnata al ponte, non ancora allo SDI. */
    case Queued = 'queued';
    /** Trasmessa allo SDI, nessuna notifica. */
    case Sent = 'sent';
    /** Ricevuta di consegna (RC). */
    case Delivered = 'delivered';
    /** Mancata consegna (MC): lo SDI l'ha accettata ma non è arrivata al cliente; è valida, il cliente la trova nel cassetto fiscale. */
    case Undelivered = 'undelivered';
    /** Notifica di esito: accettata dal committente (NE, EC01). */
    case Accepted = 'accepted';
    /** Notifica di esito: rifiutata dal committente (NE, EC02). */
    case Declined = 'declined';
    /** Notifica di scarto (NS): non è mai stata emessa, va corretta e rinviata. */
    case Rejected = 'rejected';
    /** Impossibilità di recapito (AT). */
    case Impossible = 'impossible';

    public function final(): bool
    {
        return in_array($this, [self::Accepted, self::Declined, self::Rejected, self::Impossible, self::Undelivered], true);
    }

    /** Lo scarto non conta come fattura emessa: la quota si restituisce. */
    public function refundsQuota(): bool
    {
        return $this === self::Rejected;
    }
}
