<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\GroupBookings;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Soci\Contracts\GroupPeople;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Area soci: prenotare una data per più persone (riepilogo, poi conferma), e le prenotazioni fatte da altri soci (confermare,
 * togliersi) o per altri soci (annullare). Chi prenota è il socio entrato, non la scheda aperta.
 */
final readonly class GroupBookingController
{
    /** Riepilogo in attesa di conferma, nella sessione: vale 10 minuti. */
    public const DRAFT = 'member_group_draft';

    private const DRAFT_TTL = 600;

    public function __construct(
        private CurrentMember $current,
        private GroupBookings $groups,
        private MemberActivities $activities,
        private GroupPeople $people,
    ) {}

    public function preview(Request $request, string $session): RedirectResponse
    {
        $sel = self::selection($request);
        try {
            $summary = $this->groups->preview($session, $this->current->require()['person'], $sel, (string) $request->ip());
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['group' => $e->getMessage()]);
        }
        $request->session()->put(self::DRAFT, [
            'session' => $session, 'token' => bin2hex(random_bytes(12)), 'sel' => $sel, 'total' => $summary['total'], 'until' => time() + self::DRAFT_TTL,
            'lines' => array_map(static fn (array $l): array => ['label' => $l['label'], 'amount' => $l['cents'] === 0 ? 'gratuito' : Money::format($l['cents'])], $summary['lines']),
        ]);

        return back()->with('status', 'Controlla il riepilogo e conferma: finché non confermi nessuno è prenotato.');
    }

    public function confirm(Request $request, string $session): RedirectResponse
    {
        $draft = $request->session()->get(self::DRAFT);
        $token = $request->input('token');
        if (! is_array($draft) || ($draft['session'] ?? null) !== $session || ! is_string($token) || ! is_string($draft['token'] ?? null) || ! hash_equals($draft['token'], $token)
            || ! is_int($draft['until'] ?? null) || $draft['until'] < time() || ! is_array($draft['sel'] ?? null) || ! is_int($draft['total'] ?? null)) {
            $request->session()->forget(self::DRAFT);
            throw ValidationException::withMessages(['group' => 'Il riepilogo è scaduto: scegli di nuovo le persone.']);
        }
        /** @var array{me: bool, people: list<string>, new_guests: list<array{first: string, last: string, phone: string, email: string}>, others: list<array{last: string, card: string}>} $sel */
        $sel = $draft['sel'];
        try {
            $n = $this->groups->confirm($session, $this->current->require()['person'], $sel, (string) $request->ip(), $draft['total']);
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['group' => $e->getMessage()]);
        }
        $request->session()->forget(self::DRAFT);

        return back()->with('status', $n === 1 ? 'Prenotazione registrata.' : "Prenotazioni registrate per {$n} persone.");
    }

    public function cancelDraft(Request $request): RedirectResponse
    {
        $request->session()->forget(self::DRAFT);

        return back();
    }

    /** «Cedi il posto»: la prenotazione della scheda aperta passa a un'altra persona (people[], new_guests[] o others[], una sola). */
    public function transfer(Request $request, string $booking): RedirectResponse
    {
        $sel = self::selection($request);
        try {
            $left = $this->groups->transfer($booking, $this->current->active(), $this->current->require()['person'], $sel, (string) $request->ip());
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Posto ceduto.'.($left > 0 ? ' Resta da pagare: '.Money::format($left).'. Lo trovi in «Paga online».' : ''));
    }

    public function decline(string $booking): RedirectResponse
    {
        return $this->attempt(fn () => $this->activities->decline($booking, $this->current->require()['person']), 'Fatto: non sei più in questa prenotazione.');
    }

    public function confirmForMe(string $booking): RedirectResponse
    {
        return $this->attempt(fn () => $this->activities->confirmForMe($booking, $this->current->require()['person']), 'Prenotazione confermata: ora la gestisci tu. Il contributo resta a carico di chi ha prenotato.');
    }

    public function cancelForOther(string $booking): RedirectResponse
    {
        return $this->attempt(fn () => $this->activities->cancelForOther($booking, $this->current->require()['person']), 'Prenotazione annullata.');
    }

    /** «Altri soci possono prenotarmi agli eventi e iscrivermi ai corsi», dal profilo. */
    public function othersOption(Request $request): RedirectResponse
    {
        $allowed = $request->boolean('allowed');
        $this->people->setBookableByOthers($this->current->require()['person'], $allowed);

        return back()->with('status', $allowed ? 'Altri soci possono prenotarti.' : 'Altri soci non possono più prenotarti.');
    }

    /**
     * Le persone scelte nel modulo: «me», le schede proprie e gli ospiti (people[]), gli ospiti nuovi e gli altri soci.
     *
     * @return array{me: bool, people: list<string>, new_guests: list<array{first: string, last: string, phone: string, email: string}>, others: list<array{last: string, card: string}>}
     */
    public static function selection(Request $request): array
    {
        $request->validate([
            'me' => ['boolean'],
            'people' => ['array', 'max:20'], 'people.*' => ['uuid'],
            'new_guests' => ['array', 'max:10'], 'new_guests.*.first' => ['nullable', 'string', 'max:80'], 'new_guests.*.last' => ['nullable', 'string', 'max:80'],
            'new_guests.*.phone' => ['nullable', 'string', 'max:40'], 'new_guests.*.email' => ['nullable', 'email', 'max:190'],
            'others' => ['array', 'max:10'], 'others.*.last' => ['nullable', 'string', 'max:80'], 'others.*.card' => ['nullable', 'string', 'max:40'],
        ]);
        $s = static fn (mixed $v): string => is_string($v) ? trim($v) : '';
        $guests = [];
        foreach ((array) $request->input('new_guests', []) as $g) {
            $g = is_array($g) ? $g : [];
            if ($s($g['first'] ?? null) === '' && $s($g['last'] ?? null) === '' && $s($g['phone'] ?? null) === '') {
                continue;
            }
            $guests[] = ['first' => $s($g['first'] ?? null), 'last' => $s($g['last'] ?? null), 'phone' => $s($g['phone'] ?? null), 'email' => $s($g['email'] ?? null)];
        }
        $others = [];
        foreach ((array) $request->input('others', []) as $o) {
            $o = is_array($o) ? $o : [];
            if ($s($o['last'] ?? null) === '' && $s($o['card'] ?? null) === '') {
                continue;
            }
            $others[] = ['last' => $s($o['last'] ?? null), 'card' => $s($o['card'] ?? null)];
        }

        return [
            'me' => $request->boolean('me'),
            'people' => array_values(array_unique(array_filter((array) $request->input('people', []), is_string(...)))),
            'new_guests' => $guests,
            'others' => $others,
        ];
    }

    /** @param  callable(): mixed  $action */
    private function attempt(callable $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }
}
