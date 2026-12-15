<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Quando il socio può annullare (o spostare) da solo una prenotazione a un evento (dal CancelPolicy del plugin):
 *  - prenotazione GRATUITA per quella persona: sempre, fino all'inizio dell'evento;
 *  - prenotazione A PAGAMENTO: mai, a meno che l'evento sia «annullabile»: allora fino al termine scelto (24 ore, 48 ore,
 *    una settimana prima dell'inizio; senza scelta il predefinito dell'associazione, di partenza 48 ore).
 * L'inizio è la data con l'orario; senza orario la mezzanotte di quel giorno. La segreteria può sempre annullare.
 */
final class CancelPolicy
{
    public const H24 = '24h';

    public const H48 = '48h';

    public const D7 = '7d';

    /** Termine predefinito dell'associazione per gli eventi annullabili senza un termine proprio (di partenza 48 ore). */
    public const SETTING = 'attivita.cancel_policy_default';

    public const FREE = 'free';

    public const OK = 'ok';

    public const NOT_CANCELLABLE = 'not_cancellable';

    public const DEADLINE = 'deadline_passed';

    public const STARTED = 'started';

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [self::H24 => '24 ore prima', self::H48 => '48 ore prima', self::D7 => 'Una settimana prima'];
    }

    public static function isValid(?string $policy): bool
    {
        return $policy !== null && isset(self::labels()[$policy]);
    }

    /** Il termine predefinito dell'associazione dal valore salvato: 48 ore se manca o non è valido. */
    public static function orgDefault(mixed $saved): string
    {
        return is_string($saved) && self::isValid($saved) ? $saved : self::H48;
    }

    public static function hours(string $policy): int
    {
        return [self::H24 => 24, self::H48 => 48, self::D7 => 168][$policy] ?? 48;
    }

    public static function start(string $date, ?string $time, DateTimeZone $tz): DateTimeImmutable
    {
        return new DateTimeImmutable($date.' '.($time !== null && $time !== '' ? substr($time, 0, 5) : '00:00').':00', $tz);
    }

    /**
     * @return array{allowed: bool, reason: string, deadline: DateTimeImmutable|null}
     */
    public static function evaluate(int $feeDueCents, bool $cancellable, ?string $policy, string $date, ?string $time, DateTimeImmutable $now): array
    {
        $start = self::start($date, $time, $now->getTimezone());
        if ($now >= $start) {
            return ['allowed' => false, 'reason' => self::STARTED, 'deadline' => null];
        }
        if ($feeDueCents <= 0) {
            return ['allowed' => true, 'reason' => self::FREE, 'deadline' => null];
        }
        if (! $cancellable) {
            return ['allowed' => false, 'reason' => self::NOT_CANCELLABLE, 'deadline' => null];
        }
        $deadline = $start->modify('-'.self::hours(self::isValid($policy) ? (string) $policy : self::H48).' hours');

        return ['allowed' => $now <= $deadline, 'reason' => $now <= $deadline ? self::OK : self::DEADLINE, 'deadline' => $deadline];
    }

    /** Il socio può cedere il posto a un'altra persona sempre, anche a pagamento, finché l'evento non è iniziato. */
    public static function canTransfer(string $date, ?string $time, DateTimeImmutable $now): bool
    {
        return $now < self::start($date, $time, $now->getTimezone());
    }

    /** @param  array{allowed: bool, reason: string, deadline: DateTimeImmutable|null}  $eval */
    public static function message(array $eval): string
    {
        return match ($eval['reason']) {
            self::STARTED => 'L\'evento è già iniziato.',
            self::NOT_CANCELLABLE => 'Per questo evento la prenotazione non si annulla e non si sposta da soli: per annullarla o cambiare data scrivi alla segreteria.',
            self::DEADLINE => 'Il termine per annullare o cambiare data è scaduto'.($eval['deadline'] !== null ? ' ('.$eval['deadline']->format('d/m/Y H:i').')' : '').': scrivi alla segreteria.',
            self::OK => 'Puoi annullare o cambiare data fino al '.($eval['deadline'] !== null ? $eval['deadline']->format('d/m/Y H:i') : '').'.',
            default => 'Evento gratuito: puoi annullare o cambiare data fino all\'inizio.',
        };
    }
}
