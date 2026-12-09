<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole (pure) dei rimborsi ai volontari, dal plugin (RefundRules): stati, tipi di rimborso, limiti
 * dell'autocertificazione e chi può approvare. L'art. 17 c. 3 del Codice del Terzo settore ammette il rimborso delle spese
 * effettivamente sostenute e documentate; l'autocertificazione vale fino a 10 euro al giorno e 150 euro al mese, solo se
 * l'assemblea ha deliberato i tipi di spesa e le attività. Dal 9/12/2026 i limiti sono regole fiscali dell'ente
 * (ContabilitaFiscalRules: le leggi cambiano), con quelli di legge come valori di partenza. DA FAR CONTROLLARE AI CONSULENTI.
 */
final class RefundRules
{
    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const DOCUMENTED = 'documented';

    public const SELFCERT = 'selfcert';

    public const KM = 'km';

    public const DAY_LIMIT_CENTS = 1000;

    public const MONTH_LIMIT_CENTS = 15000;

    public const MAX_CENTS = 100000000;

    /** Stati che contano per i limiti dell'autocertificazione. */
    public const COUNTED = [self::REQUESTED, self::APPROVED, self::PAID];

    public const SELF_BLOCKED = 'Non puoi approvare o pagare un rimborso a tuo nome: deve farlo un\'altra persona della segreteria o del direttivo. Per permetterlo, attiva l\'opzione nelle impostazioni dei rimborsi.';

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [self::REQUESTED => 'Da approvare', self::APPROVED => 'Approvato, da pagare', self::REJECTED => 'Rifiutato', self::PAID => 'Pagato', self::CANCELLED => 'Annullato'];
    }

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return [
            self::DOCUMENTED => 'Spesa documentata (scontrino o fattura)',
            self::SELFCERT => 'Autocertificazione (fino a 10 € al giorno e 150 € al mese)',
            self::KM => 'Rimborso chilometrico',
        ];
    }

    /**
     * Tipi proposti: il chilometrico solo se l'ente ha indicato la tariffa.
     *
     * @return array<string, string>
     */
    public static function availableKinds(int $kmRateCents): array
    {
        $k = self::kinds();
        if ($kmRateCents <= 0) {
            unset($k[self::KM]);
        }

        return $k;
    }

    /**
     * Passaggi di stato ammessi. Il plugin ammette anche «approvato → da approvare», ma nessun codice lo usa: qui non c'è.
     */
    public static function canMove(string $from, string $to): bool
    {
        $map = [
            self::REQUESTED => [self::APPROVED, self::REJECTED, self::CANCELLED],
            self::APPROVED => [self::PAID, self::REJECTED],
        ];

        return in_array($to, $map[$from] ?? [], true);
    }

    /** Il messaggio quando il passaggio non è ammesso dallo stato $from. */
    public static function moveRefusal(string $from): string
    {
        return 'Questa operazione non è possibile: la richiesta è «'.mb_strtolower(self::statuses()[$from] ?? '').'».';
    }

    /** Il giustificativo (file) è obbligatorio per le spese documentate. */
    public static function needsReceipt(string $kind): bool
    {
        return $kind === self::DOCUMENTED;
    }

    /** Importo del rimborso chilometrico: chilometri per tariffa al chilometro (in centesimi). */
    public static function kmAmount(int $km, int $rateCents): int
    {
        return max(0, $km) * max(0, $rateCents);
    }

    /**
     * Controlla l'importo di una richiesta: il motivo del rifiuto, o null se va bene.
     *
     * @param  int  $dayTotal  autocertificazioni già chieste dalla stessa persona nello stesso giorno (da approvare, approvate, pagate)
     * @param  int  $monthTotal  idem nello stesso mese solare
     */
    public static function amountRefusal(string $kind, int $cents, int $dayTotal = 0, int $monthTotal = 0, int $dayLimit = self::DAY_LIMIT_CENTS, int $monthLimit = self::MONTH_LIMIT_CENTS): ?string
    {
        if ($cents <= 0) {
            return 'Indica l\'importo.';
        }
        if ($cents > self::MAX_CENTS) {
            return 'Importo troppo alto.';
        }
        if ($kind === self::SELFCERT) {
            // Limiti dalle regole fiscali dell'ente (titolare 9/12/2026); di partenza quelli di legge.
            if ($dayTotal + $cents > $dayLimit) {
                return 'L\'autocertificazione vale fino a '.self::euro($dayLimit).' al giorno per volontario: con questa richiesta si supera il limite.';
            }
            if ($monthTotal + $cents > $monthLimit) {
                return 'L\'autocertificazione vale fino a '.self::euro($monthLimit).' al mese per volontario: con questa richiesta si supera il limite.';
            }
        }

        return null;
    }

    /**
     * Chi approva non approva, non rifiuta e non paga il proprio rimborso, salvo che l'ente lo consenta. Nel gestionale
     * l'operatore non è collegato a una scheda: come per i fondi (Audit, 30/11/2026) vale l'email, senza maiuscole e spazi.
     */
    public static function selfApprovalBlocked(?string $operatorEmail, ?string $volunteerEmail, bool $allowed): bool
    {
        $a = self::email($operatorEmail);
        $b = self::email($volunteerEmail);

        return ! $allowed && $a !== null && $a === $b;
    }

    public static function email(?string $email): ?string
    {
        $email = $email === null ? '' : mb_strtolower(trim($email));

        return $email === '' ? null : $email;
    }

    /** La data della spesa non può essere futura (date «Y-m-d»): il messaggio d'errore, o null. */
    public static function checkExpenseDate(string $date, string $today): ?string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            return 'Indica la data della spesa.';
        }

        return $date > $today ? 'La data della spesa non può essere futura.' : null;
    }

    /**
     * Primo e ultimo giorno del mese solare della data (per il limite mensile).
     *
     * @return array{0: string, 1: string}
     */
    public static function month(string $date): array
    {
        $first = substr($date, 0, 7).'-01';

        return [$first, (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d')];
    }

    /** «10 €», «12,50 €». */
    private static function euro(int $cents): string
    {
        return $cents % 100 === 0 ? number_format(intdiv($cents, 100), 0, ',', '.').' €' : number_format($cents / 100, 2, ',', '.').' €';
    }
}
