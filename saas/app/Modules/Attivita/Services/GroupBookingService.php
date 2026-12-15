<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\GroupBookings;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\MemberProfiles;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\PeopleError;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Prenotazione di una data per più persone dall'area soci (dal plugin: book_group, book_many, other_member). Chi prenota può
 * indicare sé, i minori di cui è tutore, i suoi ospiti (anche nuovi, creati al volo) e altri soci adulti con cognome e numero
 * di tessera. Prima il riepilogo con il totale, poi la conferma: si prenotano tutti o nessuno. Il contributo di tutti è a carico
 * di chi prenota (booked_by).
 *
 * Gli altri soci non si possono scoprire: ogni rifiuto che li riguarda dà la stessa frase, e i tentativi falliti sono contati
 * per socio (5 ogni 10 minuti) e per indirizzo (20 all'ora). Prima si controlla tutto ciò che non dipende da loro.
 *
 * @phpstan-type Selection array{me: bool, people: list<string>, new_guests: list<array{first: string, last: string, phone: string, email: string}>, others: list<array{last: string, card: string}>}
 * @phpstan-type Line array{label: string, cents: int}
 */
final readonly class GroupBookingService implements GroupBookings
{
    public const OTHER_FAIL = 'Non è stato possibile prenotare una delle persone indicate: controlla cognome e numero di tessera. Non è stata prenotata nessuna persona.';

    public const TOO_MANY = 'Hai fatto troppe richieste in poco tempo: riprova tra qualche minuto.';

    public const CHANGED = 'Il contributo è cambiato nel frattempo: controlla di nuovo il riepilogo.';

    private const FAILS_PER_MEMBER = 5;

    private const FAILS_PER_IP = 20;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private SessionService $sessions,
        private MemberActivitiesService $memberActivities,
        private ActivityService $activities,
        private GroupPeople $groupPeople,
        private MemberProfiles $profiles,
        private Members $members,
        private RateLimiter $limiter,
        private AuditLog $audit,
    ) {}

    /**
     * Riepilogo prima di prenotare: una riga per persona e il totale. Nessuno viene cercato tra gli altri soci: compaiono
     * come «socio con tessera n. …» con il contributo dei soci.
     *
     * @param  Selection  $sel
     * @return array{lines: list<Line>, total: int}
     */
    public function preview(string $sessionId, string $actorId, array $sel, string $ip): array
    {
        $own = $this->checkCommon($sessionId, $actorId, $sel, $ip);
        $activity = $this->activities->find($this->sessions->session($sessionId)->activity_id);
        $lines = [];
        foreach ($own as $p) {
            $lines[] = ['label' => $p['id'] === $actorId ? 'Io' : $p['name'], 'cents' => $this->sessions->previewFee($activity, $p['guest'])];
        }
        foreach ($sel['new_guests'] as $g) {
            $lines[] = ['label' => trim($g['first'].' '.$g['last']).' (ospite)', 'cents' => $this->sessions->previewFee($activity, true)];
        }
        foreach ($sel['others'] as $o) {
            // Cognome come l'ha scritto chi prenota, mai quello vero: il riepilogo non rivela se la tessera esiste.
            $lines[] = ['label' => trim($o['last']).' (socio con tessera n. '.trim($o['card']).')', 'cents' => $this->sessions->previewFee($activity, false)];
        }

        return ['lines' => $lines, 'total' => (int) array_sum(array_column($lines, 'cents'))];
    }

    /**
     * Prenota tutti, in una transazione, se il totale è ancora quello del riepilogo. Poi le email.
     *
     * @param  Selection  $sel
     * @return int persone prenotate
     */
    public function confirm(string $sessionId, string $actorId, array $sel, string $ip, int $expectedTotal): int
    {
        $own = $this->checkCommon($sessionId, $actorId, $sel, $ip);
        $s = $this->sessions->session($sessionId);
        $date = $s->session_date->format('Y-m-d');
        $others = [];
        $seen = array_column($own, 'id');
        foreach ($sel['others'] as $o) {
            $m = $this->groupPeople->otherMember($o['last'], $o['card'], $actorId, now('Europe/Rome')->toDateString());
            $existing = $m === null ? null : SessionBooking::query()->where('session_id', $s->id)->where('person_id', $m['id'])->first();
            if ($m === null || in_array($m['id'], $seen, true) || $existing?->status === 'booked' || $existing?->declined_at !== null) {
                $this->failed(count($sel['others']), $actorId, $ip);
            }
            $seen[] = $m['id'];
            $others[] = $m;
        }

        try {
            $booked = $this->connection()->transaction(function () use ($s, $actorId, $sel, $own, $others, $expectedTotal): array {
                $ids = array_column($own, 'id');
                foreach ($sel['new_guests'] as $g) {
                    $ids[] = $this->groupPeople->createGuest($actorId, $g['first'], $g['last'], $g['phone'], $g['email'] !== '' ? $g['email'] : null);
                }
                foreach ($others as $m) {
                    $ids[] = $m['id'];
                }
                $total = 0;
                $bookings = [];
                foreach ($ids as $pid) {
                    $b = $this->sessions->book($s->id, $pid, null, false, null, $actorId);
                    $total += $b->fee_due_cents;
                    $bookings[] = $b;
                }
                if ($total !== $expectedTotal) {
                    throw new ActivityError(self::CHANGED);
                }

                return $bookings;
            });
        } catch (ActivityError|PeopleError $e) {
            if ($others !== []) {
                $this->failed(count($others), $actorId, $ip);
            }
            throw $e instanceof ActivityError ? $e : new ActivityError($e->getMessage());
        }
        $this->mails($s->id, $actorId, $booked, $others);

        return count($booked);
    }

    /**
     * Controlli che non dipendono dagli altri soci. Restituisce le persone «proprie» (io, minori, ospiti esistenti).
     *
     * @param  Selection  $sel
     * @return list<array{id: string, name: string, guest: bool}>
     */
    private function checkCommon(string $sessionId, string $actorId, array $sel, string $ip): array
    {
        $n = ($sel['me'] ? 1 : 0) + count($sel['people']) + count($sel['new_guests']) + count($sel['others']);
        if ($n < 1) {
            throw new ActivityError('Scegli almeno una persona da prenotare.');
        }
        if ($n > self::MAX) {
            throw new ActivityError('Puoi prenotare al massimo '.self::MAX.' persone per volta.');
        }
        if ($sel['others'] !== [] && ($this->limiter->tooManyAttempts($this->memberKey($actorId), self::FAILS_PER_MEMBER) || $this->limiter->tooManyAttempts($this->ipKey($ip), self::FAILS_PER_IP))) {
            throw new ActivityError(self::TOO_MANY);
        }
        $this->memberActivities->assertBookable($sessionId);
        $s = $this->sessions->session($sessionId);
        $free = $this->sessions->freeSeats($s);
        if ($free === 0) {
            throw new ActivityError('Posti esauriti per questa data ('.$s->capacity.').');
        }
        if ($free !== null && $n > $free) {
            throw new ActivityError('Non ci sono posti per tutti: ne restano '.$free.'.');
        }
        if (($sel['new_guests'] !== [] || $sel['others'] !== []) && ! $this->members->isActive($actorId)) {
            throw new ActivityError('La tua tessera non è valida: non puoi prenotare. Rinnova la quota in segreteria o dalla tua area soci.');
        }

        // Le persone proprie: io, i minori di cui sono tutore (le schede dell'area soci) e i miei ospiti.
        $allowed = [];
        foreach ($this->profiles->profiles($actorId) as $p) {
            $allowed[$p['id']] = ['id' => $p['id'], 'name' => $p['name'], 'guest' => false];
        }
        foreach ($this->groupPeople->guestsOf($actorId) as $g) {
            $allowed[$g['id']] = ['id' => $g['id'], 'name' => $g['name'], 'guest' => true];
        }
        $wanted = array_values(array_unique(array_merge($sel['me'] ? [$actorId] : [], $sel['people'])));
        $own = [];
        $errors = [];
        foreach ($wanted as $pid) {
            $p = $allowed[$pid] ?? null;
            if ($p === null) {
                $errors[] = 'Persona non trovata.';

                continue;
            }
            if (SessionBooking::query()->where('session_id', $s->id)->where('person_id', $pid)->where('status', 'booked')->exists()) {
                $errors[] = $p['name'].': ha già una prenotazione per questa data.';

                continue;
            }
            $own[] = $p;
        }
        $names = [];
        foreach ($sel['new_guests'] as $g) {
            $label = trim($g['first']);
            $key = mb_strtolower(trim($g['first'].' '.$g['last']));
            if (isset($names[$key])) {
                $errors[] = $label.': compare due volte tra gli ospiti nuovi.';

                continue;
            }
            $names[$key] = true;
            foreach ($this->groupPeople->guestErrors($actorId, $g['first'], $g['last'], $g['phone']) as $e) {
                $errors[] = $label !== '' ? $label.': '.$e : $e;
            }
        }
        if ($errors !== []) {
            throw new ActivityError(implode(' ', array_values(array_unique($errors))));
        }

        return $own;
    }

    private function failed(int $count, string $actorId, string $ip): never
    {
        for ($i = 0; $i < max(1, $count); $i++) {
            $this->limiter->hit($this->memberKey($actorId), 600);
            $this->limiter->hit($this->ipKey($ip), 3600);
        }
        $this->audit->record('booking.other_member_failed', null, null, ['attempts' => $count]);

        throw new ActivityError(self::OTHER_FAIL);
    }

    /**
     * @param  list<SessionBooking>  $bookings
     * @param  list<array{id: string, name: string, email: string, card: string}>  $others
     */
    private function mails(string $sessionId, string $actorId, array $bookings, array $others): void
    {
        try {
            $s = $this->sessions->session($sessionId);
            $activity = $this->activities->find($s->activity_id);
            $when = $s->session_date->format('d/m/Y').(is_string($s->start_time) && $s->start_time !== '' ? ' alle '.substr($s->start_time, 0, 5) : '');
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            $actor = $this->connection()->table('app.people')->where('id', $actorId)->first(['first_name', 'last_name', 'email']);
            $actorName = trim(self::field($actor, 'first_name').' '.self::field($actor, 'last_name'));
            $names = array_map(fn (SessionBooking $b): string => $b->person_id === $actorId ? 'te' : $this->sessions->payerLabel($b), $bookings);
            $email = self::field($actor, 'email');
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                Notification::route('mail', $email)->notify(new GroupBookingNotification(OrgTexts::say('Prenotazione: {attivita}', ['attivita' => $activity->name]), 'Ciao '.self::field($actor, 'first_name').',', [
                    OrgTexts::say('hai prenotato «{attivita}» del {quando} per: {persone}.', ['attivita' => $activity->name, 'quando' => $when, 'persone' => implode(', ', $names)]),
                    OrgTexts::say('Il contributo di tutte le persone prenotate è a tuo carico. Lo trovi in «Quote», nell\'area soci.'),
                    OrgTexts::say('Puoi annullare dall\'area soci.'),
                ], $area, $org));
            }
            foreach ($others as $m) {
                Notification::route('mail', $m['email'])->notify(new GroupBookingNotification(OrgTexts::say('Prenotazione per te: {attivita}', ['attivita' => $activity->name]), 'Ciao '.explode(' ', $m['name'])[0].',', [
                    OrgTexts::say('{chi} ha prenotato per te «{attivita}» del {quando}.', ['chi' => $actorName, 'attivita' => $activity->name, 'quando' => $when]),
                    OrgTexts::say('Il contributo, se previsto, è a suo carico.'),
                    OrgTexts::say('Se non vuoi partecipare puoi toglierti dall\'area soci.'),
                    OrgTexts::say('Se non vuoi che altri soci prenotino per te, spegni l\'opzione nel tuo profilo.'),
                ], $area, $org));
            }
        } catch (Throwable $e) {
            report($e); // le prenotazioni sono fatte: un errore di posta non le annulla
        }
    }

    private function memberKey(string $actorId): string
    {
        return 'group-other-fail:m:'.$this->context->require()->id.':'.$actorId;
    }

    private function ipKey(string $ip): string
    {
        return 'group-other-fail:ip:'.hash('sha256', $ip);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    /** Importo per il riepilogo. */
    public static function money(int $cents): string
    {
        return $cents === 0 ? 'gratuito' : Money::format($cents);
    }

    /** Un campo di testo di una riga letta dal database (vuoto se la riga o il campo mancano). */
    private static function field(?object $row, string $key): string
    {
        $v = $row === null ? null : (get_object_vars($row)[$key] ?? null);

        return is_string($v) ? $v : '';
    }
}
