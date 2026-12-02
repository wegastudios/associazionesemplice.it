<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Gruppi di destinatari delle comunicazioni (add-on Comunicazioni, dal plugin Broadcasts). Escludono sempre le schede
 * cancellate o anonimizzate; chi ha lasciato l'associazione resta solo in «Scaduti».
 */
enum AudienceGroup: string
{
    /** Tutte le persone in anagrafica che non hanno lasciato l'associazione. */
    case All = 'all';

    /** Soci con la tessera valida oggi (o fondatori). */
    case Active = 'active';

    /** Soci in regola la cui tessera scade entro i giorni dei promemoria (impostazione dei promemoria, di partenza 30). */
    case Expiring = 'expiring';

    /** Soci (ordinari e volontari) che hanno avuto una tessera e oggi non l'hanno più valida. */
    case Expired = 'expired';

    case Volunteers = 'volunteers';

    case Guests = 'guests';

    /** Persone che non hanno accettato il regolamento. */
    case WithoutRules = 'without_rules';
}
