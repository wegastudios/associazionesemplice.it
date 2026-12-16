<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Services\CardDesign;
use App\Modules\AreaSoci\Services\CardPdf;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberCardLink;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\AreaSoci\Wallet\MemberWallet;
use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Comunicazioni\Contracts\MemberNotices;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\MemberReceipts;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Input;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Documenti\Contracts\QrCode;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\MemberProfiles;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Contracts\Regulation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Le pagine del socio: tessera, profilo, quote e ricevute, eventi con prenotazione. */
final readonly class MemberAreaController
{
    private const DAYS = ['lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];

    private const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    public function __construct(
        private CardPdf $cardPdf,
        private CardDesign $cardDesign,
        private AnnualStatements $statements,
        private MemberNotices $notices,
        private Regulation $regulation,
        private CurrentMember $current,
        private MemberPage $memberPage,
        private MemberProfiles $profiles,
        private MemberReceipts $receipts,
        private MemberActivities $activities,
        private OnlinePayments $payments,
        private DonationInvites $invites,
        private GroupPeople $groupPeople,
        private Credits $credits,
        private MemberWallet $wallet,
        private Features $features,
    ) {}

    public function card(Request $request): Response
    {
        $card = $this->profiles->card($this->current->active()) ?? abort(404);
        $verify = $card['member'] ? $this->verifyUrl($request, $card['id'], $card['qr_version']) : null;

        return $this->page('AreaSoci/Tessera', [
            'card' => $card,
            // Il collegamento agli avvisi: solo se ce n'è da leggere o da scrivere.
            'notices' => $this->notices->board($this->current->ids(), 1) !== [] || $this->notices->leading($this->current->require()['person']) !== [],
            'rules' => $this->regulation->pending($card['id']),
            'due' => $this->due(),
            'qr' => $verify === null ? null : QrCode::svg($verify, 4, 'Codice QR della tessera'),
            // Tessera nel telefono: i due pulsanti solo se l'associazione li ha accesi e il socio è in regola.
            'wallet' => ! $card['member'] || $card['left'] || $card['suspended'] ? null : ['apple' => $this->wallet->appleReady(), 'google' => $this->wallet->googleReady()],
        ]);
    }

    /**
     * Quanto resta da pagare in tutto, anche per i posti prenotati o ceduti ad altri; null se niente.
     *
     * @return array{count: int, total: string}|null
     */
    private function due(): ?array
    {
        $dues = $this->payments->dues($this->current->ids());

        return $dues === [] ? null : ['count' => count($dues), 'total' => Money::format((int) array_sum(array_column($dues, 'amount_cents')))];
    }

    /** La tessera della scheda aperta, da stampare. */
    public function cardPdf(Request $request): HttpResponse
    {
        $card = $this->profiles->card($this->current->active()) ?? abort(404);
        abort_unless($card['member'], 404);
        $verify = $this->verifyUrl($request, $card['id'], $card['qr_version']);

        $color = $this->cardDesign->color();
        $pdf = $this->cardPdf->render($this->current->require()['org_name'], $card, $verify, $color,
            $this->cardDesign->jpeg('logo', $color), $this->cardDesign->jpeg('background', '#ffffff', CardPdf::BACKGROUND_RATIO));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="tessera.pdf"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Il link del codice della tessera resta sullo stesso indirizzo da cui il socio è entrato (anche il dominio proprio). */
    private function verifyUrl(Request $request, string $personId, int $version): string
    {
        return str_starts_with((string) $request->route()?->getName(), 'custom.')
            ? URL::signedRoute('custom.member.verify', ['host' => $request->getHost(), 'person' => $personId, 'v' => $version])
            : MemberCardLink::verify($this->current->require()['org_slug'], $personId, $version);
    }

    public function profile(Request $request, TwoFactorController $twoFactor): Response
    {
        $id = $this->current->active();

        return $this->page('AreaSoci/Profilo', [
            'card' => $this->profiles->card($id) ?? abort(404),
            'consents' => $this->profiles->consents($id, $this->current->require()['org_name']),
            'details' => $this->profiles->details($id) ?? abort(404),
            // Verifica in due passaggi: della scheda di chi è entrato (non di un minore aperto da un tutore).
            'twoFactor' => $twoFactor->profileData($request, AccessController::org($request)['name']),
            'bookableByOthers' => $this->groupPeople->bookableByOthers($this->current->require()['person']),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['phone' => ['nullable', 'string', 'max:40'], 'address' => ['nullable', 'string', 'max:255'], 'tax_code' => ['nullable', 'string', 'max:32']], [], ['phone' => 'telefono', 'tax_code' => 'codice fiscale']));
        try {
            $this->profiles->updateContacts($this->current->active(), Input::optionalString($data, 'phone'), Input::optionalString($data, 'address'),
                $request->has('tax_code') ? (Input::optionalString($data, 'tax_code') ?? '') : null);
        } catch (PeopleError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Dati aggiornati.');
    }

    public function consent(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['channel' => ['required', 'string', 'max:20'], 'granted' => ['required', 'boolean']]));
        try {
            $this->profiles->setConsent($this->current->active(), (string) Input::optionalString($data, 'channel'), Input::bool($data, 'granted', false), $this->current->require()['person']);
        } catch (PeopleError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Consenso aggiornato.');
    }

    /** Il regolamento della scheda aperta: lo accetta il socio, o il genitore per il minore. */
    public function acceptRules(): RedirectResponse
    {
        $this->regulation->accept($this->current->active(), $this->current->require()['person']);

        return back()->with('status', 'Regolamento accettato.');
    }

    public function regenerateCard(): RedirectResponse
    {
        try {
            $this->profiles->regenerateCardCode($this->current->active());
        } catch (PeopleError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Codice rigenerato: quello vecchio non vale più.');
    }

    public function payments(): Response
    {
        $ids = [$this->current->active()];

        return $this->page('AreaSoci/Quote', [
            'due' => $this->due(),
            'details' => $this->profiles->details($this->current->active()) ?? abort(404),
            'enrollments' => array_map(static fn (array $e): array => $e + ['due_label' => Money::format($e['due']), 'paid_label' => Money::format($e['paid']),
                'missing' => Money::format(max(0, $e['due'] - $e['paid']))], $this->activities->enrollments($ids)),
            'receipts' => array_map(static fn (array $r): array => $r + ['total_label' => Money::format($r['total'])], $this->receipts->forPeople($ids)),
            'statementYears' => $this->statements->years($this->current->active()),
            'coins' => $this->coins(),
        ]);
    }

    /**
     * Moneta interna: saldo, ricarica e ultimi movimenti della scheda aperta (null se spenta o se non è di un socio).
     *
     * @return array<string, mixed>|null
     */
    private function coins(): ?array
    {
        $c = $this->credits->summary($this->current->active());
        if ($c === null) {
            return null;
        }

        return ['plural' => $c['plural'], 'balance_label' => $c['balance_label'], 'can_buy' => $c['packs'] && $this->payments->providers() !== [],
            // Con la scadenza a fine anno sociale scelta dall'associazione: il giorno in cui il saldo non usato scade.
            'expires_on' => $c['expires_on'] !== null ? date('d/m/Y', (int) strtotime($c['expires_on'])) : null,
            'recent' => array_map(static fn (array $m): array => $m + ['day' => date('d/m/Y', (int) strtotime($m['date'])), 'delta_label' => ($m['delta'] > 0 ? '+' : '').$m['delta']], $c['recent'])];
    }

    public function receipt(string $receipt): HttpResponse
    {
        try {
            $doc = $this->receipts->pdf($receipt, $this->current->ids()) ?? abort(404);
        } catch (LedgerError $e) {
            return response($e->getMessage(), 409, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response($doc['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$doc['filename'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** «Aggiungi al calendario» (piano turni, PR 7): il file .ics con le date prenotate e i turni della scheda aperta. */
    public function calendar(): HttpResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);

        return response($this->activities->calendar($this->current->active()), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="calendario.ics"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Il biglietto QR di una prenotazione dell'evento (se l'evento lo prevede): lo mostra il socio all'ingresso. */
    public function ticket(string $booking): Response
    {
        try {
            $t = $this->activities->ticket($booking, $this->current->active());
        } catch (ActivityError $e) {
            abort(404, $e->getMessage());
        }

        return $this->page('AreaSoci/Biglietto', ['ticket' => ['label' => $this->rangeLabel($t['date'], $t['end_date'])] + $t]);
    }

    public function events(): Response
    {
        return $this->page('AreaSoci/Eventi', [
            'calendar' => $this->features->enabled(Feature::Shifts),
            'online' => $this->payments->providers() !== [],
            'justBooked' => session()->pull('invite_after_booking') === true && $this->invites->enabled(DonationInvites::CONFIRM),
            'events' => array_map(fn (array $e): array => ['moves' => $this->moveOptions($e['moves'])] + $e + [
                'label' => $this->rangeLabel($e['date'], $e['end_date']), 'closed_label' => $e['closed'] ? 'Prenotazioni online chiuse: per questa data rivolgiti alla segreteria.' : null, 'fee_label' => Money::format($e['fee']), 'due' => max(0, $e['fee'] - $e['paid']),
            ], $this->activities->upcoming($this->current->active())),
            // Prenotare per più persone: chi è entrato, le sue schede (minori) e i suoi ospiti; gli ospiti nuovi e gli altri soci si scrivono nel modulo.
            'group' => [
                'people' => array_merge(
                    array_map(static fn (array $p): array => ['id' => $p['id'], 'name' => $p['own'] ? 'Io' : $p['name'], 'me' => $p['own']], $this->profiles->profiles($this->current->require()['person'])),
                    array_map(static fn (array $g): array => ['id' => $g['id'], 'name' => $g['name'].' (ospite)', 'me' => false], $this->groupPeople->guestsOf($this->current->require()['person'])),
                ),
                'draft' => $this->draft(),
                'forOthers' => array_map(fn (array $b): array => $b + ['label' => $this->rangeLabel($b['date'], null), 'fee_label' => Money::format($b['fee'])],
                    $this->activities->bookedForOthers($this->current->require()['person'])),
            ],
        ]);
    }

    /** @return array{session: string, token: string, lines: list<array{label: string, amount: string}>, total: string}|null */
    private function draft(): ?array
    {
        $d = session()->get(GroupBookingController::DRAFT);
        if (! is_array($d) || ! is_int($d['until'] ?? null) || $d['until'] < time() || ! is_string($d['session'] ?? null) || ! is_string($d['token'] ?? null) || ! is_array($d['lines'] ?? null) || ! is_int($d['total'] ?? null)) {
            return null;
        }
        /** @var list<array{label: string, amount: string}> $lines */
        $lines = $d['lines'];

        return ['session' => $d['session'], 'token' => $d['token'], 'lines' => $lines, 'total' => $d['total'] === 0 ? 'gratuito' : Money::format($d['total'])];
    }

    public function book(string $session): RedirectResponse
    {
        $done = $this->attempt(fn () => $this->activities->book($session, $this->current->active()), $this->payments->providers() === [] ? 'Prenotazione registrata: il contributo si paga in segreteria.' : 'Prenotazione registrata: il contributo si paga in segreteria o da «Quote».');

        // Se la prenotazione è riuscita (altrimenti attempt() ha già fermato tutto), la pagina può invitare a donare.
        return $done->with('invite_after_booking', true);
    }

    public function cancel(string $booking): RedirectResponse
    {
        return $this->attempt(fn () => $this->activities->cancel($booking, $this->current->active()), 'Prenotazione annullata.');
    }

    /** Cambia data o turno (dal plugin 1.4.2): la stessa prenotazione su un'altra data dello stesso evento. */
    public function move(Request $request, string $booking): RedirectResponse
    {
        $data = Input::of($request->validate(['to_session_id' => ['required', 'uuid']]));

        return $this->attempt(fn () => $this->activities->move($booking, $this->current->active(), Input::string($data, 'to_session_id')), 'Prenotazione spostata sulla data nuova.');
    }

    /**
     * Le date su cui spostare una prenotazione, con l'etichetta da mostrare.
     *
     * @param  list<array{id: string, date: string, end_date: string|null, start: string|null}>  $targets
     * @return list<array{id: string, label: string}>
     */
    private function moveOptions(array $targets): array
    {
        return array_map(fn (array $t): array => ['id' => $t['id'], 'label' => $this->rangeLabel($t['date'], $t['end_date']).(is_string($t['start']) && $t['start'] !== '' ? ', ore '.substr($t['start'], 0, 5) : '')], $targets);
    }

    public function waitlist(string $session): RedirectResponse
    {
        return $this->attempt(fn () => $this->activities->joinWaitlist($session, $this->current->active()), 'Sei in lista d\'attesa: se si libera un posto diventa tuo e ricevi un\'email.');
    }

    /** La pagina che si apre leggendo il QR della tessera: dice solo se la tessera è valida oggi. */
    public function verify(Request $request, string $person): Response
    {
        $card = $this->profiles->card($person);
        // Il codice vale solo se porta la versione attuale: chi l'ha rigenerato ha invalidato quello vecchio (senza versione = la prima).
        $given = $request->query('v');
        if ($card !== null && (is_string($given) ? (int) $given : 1) !== $card['qr_version']) {
            $card = null;
        }
        $org = AccessController::org($request);

        return Inertia::render('AreaSoci/Verifica', [
            'orgName' => $org['name'],
            'card' => $card === null ? null : [
                'name' => $card['first_name'].' '.mb_substr($card['last_name'], 0, 1).'.', 'number' => $card['card_number'],
                'active' => $card['active'] && ! $card['suspended'], 'year' => $card['year'],
            ],
        ]);
    }

    /** @param  array<string, mixed>  $props */
    private function page(string $component, array $props): Response
    {
        return Inertia::render($component, $props + ['member' => $this->memberPage->props()]);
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

    /** «dal 12 al 14 giugno», «dal 30 maggio al 2 giugno»; una data di un giorno è «sabato 13 giugno». */
    private function rangeLabel(string $date, ?string $endDate): string
    {
        if ($endDate === null) {
            return $this->dayLabel($date);
        }
        $a = (int) strtotime($date);
        $b = (int) strtotime($endDate);
        $from = self::MONTHS[(int) date('n', $a) - 1];
        $to = self::MONTHS[(int) date('n', $b) - 1];

        return 'dal '.date('j', $a).($from === $to ? '' : ' '.$from).' al '.date('j', $b).' '.$to;
    }

    private function dayLabel(string $date): string
    {
        $t = (int) strtotime($date);

        return self::DAYS[(int) date('N', $t) - 1].' '.date('j', $t).' '.self::MONTHS[(int) date('n', $t) - 1];
    }
}
