<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\GroupBookings;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgContext;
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

    public const TRANSFER_FAIL = 'Non è stato possibile cedere il posto alla persona indicata: controlla cognome e numero di tessera.';

    private const CARD_INVALID = 'La tua tessera non è valida: non puoi prenotare. Rinnova la quota in segreteria o dalla tua area soci.';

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
        private BookingTransferService $transfers,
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

    public function transfer(string $bookingId, string $personId, string $actorId, array $sel, string $ip): int
    {
        $b = $this->sessions->booking($bookingId);
        if ($b->person_id !== $personId || $b->status !== 'booked') {
            throw new ActivityError('Prenotazione non trovata.');
        }
        if ($b->confirmed_at === null && $this->sessions->forAnotherMember($b)) {
            throw new ActivityError('Questa prenotazione l\'ha fatta un altro socio: confermala prima di cedere il posto.');
        }
        if ($b->package_of !== null || $b->package_entries > 1 || $b->price_list !== null) {
            throw new ActivityError('Questa prenotazione fa parte di un listino o di un pacchetto: per cedere il posto scrivi alla segreteria.');
        }
        if (! $this->members->isActive($personId)) {
            throw new ActivityError($personId === $actorId ? 'La tua tessera non è valida: non puoi cedere il posto. Rinnova la quota in segreteria o dalla tua area soci.'
                : 'La tessera di questa persona non è valida: non puoi cedere il suo posto. Rinnova la quota in segreteria o dalla tua area soci.');
        }
        $people = array_values(array_unique(array_merge($sel['me'] ? [$actorId] : [], $sel['people'])));
        $n = count($people) + count($sel['new_guests']) + count($sel['others']);
        if ($n === 0) {
            throw new ActivityError('Scegli a chi cedere il posto, oppure scrivi nome e cognome di un nuovo ospite.');
        }
        if ($n > 1) {
            throw new ActivityError('Il posto si cede a una persona sola: indicane una.');
        }
        // Prima tutto ciò che non dipende da chi riceve il posto.
        $this->transfers->assertTransferable($b, true);

        $guest = $sel['new_guests'][0] ?? null;
        $other = $sel['others'][0] ?? null;
        if (($guest !== null || $other !== null) && ! $this->members->isActive($actorId)) {
            throw new ActivityError(self::CARD_INVALID);
        }
        if ($other !== null) {
            return $this->transferToMember($b, $actorId, $other, $ip);
        }
        $own = $people[0] ?? '';
        if ($guest === null && ! in_array($own, $this->ownPeople($actorId), true)) {
            throw new ActivityError('Persona non trovata.');
        }

        try {
            // L'ospite nuovo si crea nella stessa transazione: se il posto non si cede non resta nemmeno lui.
            $to = $this->connection()->transaction(function () use ($b, $actorId, $guest, $own): SessionBooking {
                $toId = $guest === null ? $own : $this->groupPeople->createGuest($actorId, $guest['first'], $guest['last'], $guest['phone'], $guest['email'] !== '' ? $guest['email'] : null);

                return $this->transfers->byMember($b->id, $toId, $actorId);
            });
        } catch (PeopleError $e) {
            throw new ActivityError($e->getMessage());
        } catch (LedgerError) {
            throw new ActivityError(self::ledgerMessage());
        }

        return $this->transfers->remaining($to);
    }

    /**
     * Il posto a un altro socio: stessi limiti e stessa frase per ogni rifiuto che lo riguarda, come nella prenotazione per più
     * persone. Riceve un'email e può confermare o togliersi; il contributo resta a chi cede.
     *
     * @param  array{last: string, card: string}  $other
     */
    private function transferToMember(SessionBooking $b, string $actorId, array $other, string $ip): int
    {
        if ($this->limiter->tooManyAttempts($this->memberKey($actorId), self::FAILS_PER_MEMBER) || $this->limiter->tooManyAttempts($this->ipKey($ip), self::FAILS_PER_IP)) {
            throw new ActivityError(self::TOO_MANY);
        }
        $m = $this->groupPeople->otherMember($other['last'], $other['card'], $actorId, now('Europe/Rome')->toDateString());
        $existing = $m === null ? null : SessionBooking::query()->where('session_id', $b->session_id)->where('person_id', $m['id'])->first();
        if ($m === null || $m['id'] === $b->person_id || $existing?->status === 'booked' || $existing?->declined_at !== null) {
            $this->failed(1, $actorId, $ip, self::TRANSFER_FAIL);
        }
        try {
            $to = $this->transfers->byMember($b->id, $m['id'], $actorId);
        } catch (ActivityError) {
            $this->failed(1, $actorId, $ip, self::TRANSFER_FAIL);
        } catch (LedgerError) {
            throw new ActivityError(self::ledgerMessage());
        }
        $this->transferMail($to, $actorId, $m);

        return $this->transfers->remaining($to);
    }

    private static function ledgerMessage(): string
    {
        return 'Il contributo già versato per questo posto non si può intestare a un\'altra persona (per esempio perché l\'anno fiscale è chiuso): per cedere il posto scrivi alla segreteria.';
    }

    /** @param  array{id: string, name: string, email: string, card: string}  $to */
    private function transferMail(SessionBooking $b, string $actorId, array $to): void
    {
        try {
            $s = $this->sessions->session($b->session_id);
            $activity = $this->activities->find($s->activity_id);
            $when = $s->session_date->format('d/m/Y').(is_string($s->start_time) && $s->start_time !== '' ? ' alle '.substr($s->start_time, 0, 5) : '');
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            $actor = $this->connection()->table('app.people')->where('id', $actorId)->first(['first_name', 'last_name']);
            $first = $this->connection()->table('app.people')->where('id', $to['id'])->first(['first_name']);
            Notification::route('mail', $to['email'])->notify(new GroupBookingNotification('Un posto per te: '.$activity->name, 'Ciao '.self::field($first, 'first_name').',', [
                trim(self::field($actor, 'first_name').' '.self::field($actor, 'last_name'))." ti ha ceduto il posto per «{$activity->name}» del {$when}.",
                'Il contributo, se previsto, è a suo carico.',
                'Dall\'area soci puoi confermare o, se non vuoi partecipare, toglierti.',
                'Se non vuoi che altri soci prenotino per te, spegni l\'opzione nel tuo profilo.',
            ], $area, $org));
        } catch (Throwable $e) {
            report($e); // il posto è ceduto: un errore di posta non lo annulla
        }
    }

    /** @return list<string> chi è entrato, i minori di cui è tutore e i suoi ospiti */
    private function ownPeople(string $actorId): array
    {
        return array_merge(array_column($this->profiles->profiles($actorId), 'id'), array_column($this->groupPeople->guestsOf($actorId), 'id'));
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
            throw new ActivityError(self::CARD_INVALID);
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

    private function failed(int $count, string $actorId, string $ip, string $message = self::OTHER_FAIL): never
    {
        for ($i = 0; $i < max(1, $count); $i++) {
            $this->limiter->hit($this->memberKey($actorId), 600);
            $this->limiter->hit($this->ipKey($ip), 3600);
        }
        $this->audit->record('booking.other_member_failed', null, null, ['attempts' => $count]);

        throw new ActivityError($message);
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
                Notification::route('mail', $email)->notify(new GroupBookingNotification('Prenotazione: '.$activity->name, 'Ciao '.self::field($actor, 'first_name').',', [
                    "hai prenotato «{$activity->name}» del {$when} per: ".implode(', ', $names).'.',
                    'Il contributo di tutte le persone prenotate è a tuo carico. Lo trovi in «Quote», nell\'area soci.',
                    'Puoi annullare dall\'area soci.',
                ], $area, $org));
            }
            foreach ($others as $m) {
                Notification::route('mail', $m['email'])->notify(new GroupBookingNotification('Prenotazione per te: '.$activity->name, 'Ciao '.explode(' ', $m['name'])[0].',', [
                    "{$actorName} ha prenotato per te «{$activity->name}» del {$when}.",
                    'Il contributo, se previsto, è a suo carico.',
                    'Se non vuoi partecipare puoi toglierti dall\'area soci.',
                    'Se non vuoi che altri soci prenotino per te, spegni l\'opzione nel tuo profilo.',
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
