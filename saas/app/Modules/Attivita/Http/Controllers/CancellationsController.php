<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\ActivityCancellation;
use App\Modules\Attivita\Services\RegistrationCancellation;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Cancellare un'iscrizione o una prenotazione (R2) o annullare un'attività (R3), con la sorte degli incassi. Spento per l'associazione con Feature::Refunds. */
final readonly class CancellationsController
{
    public function __construct(
        private RegistrationCancellation $cancellations,
        private SessionService $sessions,
        private ActivityCancellation $activityCancellation,
        private Features $features,
    ) {}

    public function show(Request $request, string $activity, string $person): Response
    {
        return $this->page($request, $activity, $person, null);
    }

    public function showBooking(Request $request, string $booking): Response
    {
        $this->enabled();
        try {
            $b = $this->sessions->booking($booking);
            $activity = $this->sessions->session($b->session_id)->activity_id;
        } catch (ActivityError) {
            abort(404);
        }

        return $this->page($request, $activity, $b->person_id, $b->id);
    }

    public function cancel(Request $request, string $activity, string $person): RedirectResponse
    {
        return $this->run($request, $activity, $person, null);
    }

    public function cancelBooking(Request $request, string $booking): RedirectResponse
    {
        $this->enabled();
        try {
            $b = $this->sessions->booking($booking);
            $activity = $this->sessions->session($b->session_id)->activity_id;
        } catch (ActivityError) {
            abort(404);
        }

        return $this->run($request, $activity, $b->person_id, $b->id);
    }

    /** «Annulla l'attività» (R3): anteprima. */
    public function showActivity(Request $request, string $activity): Response
    {
        $this->enabled();
        try {
            $p = $this->activityCancellation->preview($activity);
        } catch (ActivityError) {
            abort(404);
        }
        $money = $p['refund_cents'] > 0 || $p['void_count'] > 0 || $p['favor_cents'] > 0;

        return Inertia::render('Attivita/AnnullaAttivita', [
            'activity' => ['id' => $activity, 'name' => $p['name']],
            'counts' => ['sessions' => $p['sessions'], 'bookings' => $p['bookings'], 'enrollments' => $p['enrollments'], 'recipients' => $p['recipients']],
            'refund' => ['count' => $p['refund_count'], 'amount' => Money::format($p['refund_cents']), 'partial_count' => $p['partial_count'], 'partial' => Money::format($p['partial_cents'])],
            'toVoid' => ['count' => $p['void_count'], 'amount' => Money::format($p['void_cents'])],
            'kept' => ['count' => $p['kept_count'], 'amount' => Money::format($p['kept_cents'])],
            'expenses' => ['count' => $p['expense_count'], 'amount' => Money::format($p['expense_cents'])],
            'favor' => $p['favor_cents'] > 0 ? Money::format($p['favor_cents']) : null,
            'canVoid' => $p['can_void'],
            'blockers' => $p['blockers'],
            'needsRefundRight' => $money && ! ($request->user()?->can('accounting.refund') ?? false),
        ]);
    }

    public function cancelActivity(Request $request, string $activity): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['mode' => ['required', Rule::in([ActivityCancellation::REFUND, ActivityCancellation::VOID])], 'notify' => ['boolean'], 'void_costs' => ['boolean']]));
        try {
            $p = $this->activityCancellation->preview($activity);
            if (($p['refund_cents'] > 0 || $p['void_count'] > 0 || $p['favor_cents'] > 0) && ! ($request->user()?->can('accounting.refund') ?? false)) {
                throw new ActivityError('Per restituire o annullare gli incassi serve anche il permesso dei rimborsi.');
            }
            $sum = $this->activityCancellation->cancel($activity, Input::string($data, 'mode'), $request->boolean('void_costs'), $request->boolean('notify'));
        } catch (ActivityError|LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
        $parts = [];
        if ($sum['refunds'] > 0) {
            $parts[] = 'restituiti '.Money::format($sum['refund_cents']).' in prima nota';
        }
        if ($sum['voided'] > 0) {
            $parts[] = ($sum['voided'] === 1 ? '1 incasso annullato' : $sum['voided'].' incassi annullati');
        }
        if ($sum['expenses_voided'] > 0) {
            $parts[] = ($sum['expenses_voided'] === 1 ? '1 spesa annullata' : $sum['expenses_voided'].' spese annullate');
        }
        if ($sum['favor_cents'] > 0) {
            $parts[] = 'restituiti '.Money::format($sum['favor_cents']).' a favore';
        }
        if ($sum['fund_released'] > 0) {
            $parts[] = 'liberati '.Money::format($sum['fund_released']).' dal fondo dell\'attività';
        }

        return redirect('/gestionale/attivita/'.$activity)->with('status', 'Attività annullata e archiviata'.($parts !== [] ? ': '.implode(', ', $parts) : '').'.'
            .($sum['notified'] > 0 ? ' Avvisi inviati: '.$sum['notified'].'.' : ''));
    }

    private function page(Request $request, string $activity, string $person, ?string $booking): Response
    {
        $this->enabled();
        try {
            $p = $this->cancellations->preview($activity, $person, $booking);
        } catch (ActivityError) {
            abort(404);
        }

        return Inertia::render('Attivita/CancellaIscrizione', [
            'activity' => ['id' => $activity, 'name' => $p['activity']],
            'person' => $p['person'],
            'booking' => $booking,
            'sessionDate' => $p['session_date'] === null ? null : date('d/m/Y', (int) strtotime($p['session_date'])),
            'open' => array_map(static fn (array $o): array => ['date' => date('d/m/Y', (int) strtotime($o['date'])), 'amount' => Money::format($o['cents'])], $p['open']),
            'openTotal' => Money::format($p['open_cents']),
            'favor' => $p['favor_cents'] > 0 ? Money::format($p['favor_cents']) : null,
            'kept' => RegistrationCancellation::keptText($p['kept_count'], $p['kept_cents'], $p['debt_cents'], $p['credit_cents']),
            'canVoid' => $p['can_void'],
            'blockers' => $p['blockers'],
            'needsRefundRight' => ($p['open'] !== [] || $p['favor_cents'] > 0) && ! ($request->user()?->can('accounting.refund') ?? false),
        ]);
    }

    private function run(Request $request, string $activity, string $person, ?string $booking): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['mode' => ['required', Rule::in([RegistrationCancellation::REFUND, RegistrationCancellation::VOID])], 'notify' => ['boolean']]));
        try {
            $p = $this->cancellations->preview($activity, $person, $booking);
            if (($p['open'] !== [] || $p['favor_cents'] > 0) && ! ($request->user()?->can('accounting.refund') ?? false)) {
                throw new ActivityError('Per restituire o annullare gli incassi serve anche il permesso dei rimborsi.');
            }
            $user = $request->user()?->getAuthIdentifier();
            $sum = $this->cancellations->cancel($activity, $person, $booking, Input::string($data, 'mode'), $request->boolean('notify'), is_string($user) ? $user : null);
        } catch (ActivityError|LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
        $what = $booking === null ? 'Iscrizione cancellata' : 'Prenotazione cancellata';
        $parts = [];
        if ($sum['refunds'] > 0) {
            $parts[] = 'restituiti '.Money::format($sum['refund_cents']).' in prima nota';
        }
        if ($sum['voided'] > 0) {
            $parts[] = ($sum['voided'] === 1 ? '1 incasso annullato' : $sum['voided'].' incassi annullati');
        }
        if ($sum['favor_cents'] > 0) {
            $parts[] = 'restituiti '.Money::format($sum['favor_cents']).' a favore';
        }

        return redirect('/gestionale/attivita/'.$activity)->with('status', $what.($parts !== [] ? ': '.implode(', ', $parts) : '').'.'.($sum['notified'] ? ' Avviso inviato.' : ''));
    }

    private function enabled(): void
    {
        abort_unless($this->features->enabled(Feature::Refunds), 404);
    }
}
