<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * I tipi di promemoria per email che l'ente accende e spegne uno per uno, come nel plugin (reminders_membership, _dues, _events,
 * _polls, _loans) più i certificati medici. Valgono solo con la spunta generale «soci.reminders_enabled»; se l'ente non ha mai
 * scelto sono accesi. Ogni modulo chiede qui prima del suo giro.
 */
final class ReminderKinds
{
    public const MEMBERSHIP = 'membership';

    public const CERTIFICATES = 'certificates';

    public const EVENTS = 'events';

    public const DUES = 'dues';

    public const POLLS = 'polls';

    public const LOANS = 'loans';

    public const LABELS = [
        self::MEMBERSHIP => 'Tessera in scadenza o scaduta da poco',
        self::CERTIFICATES => 'Certificato medico in scadenza o scaduto da poco',
        self::EVENTS => 'Eventi e lezioni: il giorno prima, a chi è prenotato',
        self::DUES => 'Mensilità dei corsi: dopo l\'ultima lezione del mese, a chi non ha ancora pagato il mese dopo',
        self::POLLS => 'Votazioni e sondaggi: all\'apertura e prima della chiusura, a chi non ha ancora votato',
        self::LOANS => 'Prestiti: quando il rientro di un bene è scaduto',
    ];

    public static function on(OrgSettings $settings, string $kind): bool
    {
        return $settings->get(self::key($kind), true) !== false;
    }

    public static function key(string $kind): string
    {
        return 'soci.reminders_'.$kind;
    }

    /** @return list<string> i tipi che questa associazione può usare: gli altri hanno la funzione spenta */
    public static function available(Features $features, AddOns $addOns): array
    {
        return array_values(array_filter(array_keys(self::LABELS), static fn (string $kind): bool => match ($kind) {
            self::EVENTS => $features->enabled(Feature::Shifts),
            self::DUES => $features->enabled(Feature::CourseDues),
            self::POLLS, self::LOANS => $addOns->enabled(Feature::AssociationLife),
            default => true,
        }));
    }
}
