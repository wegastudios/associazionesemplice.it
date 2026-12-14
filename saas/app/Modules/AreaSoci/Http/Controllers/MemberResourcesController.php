<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Input;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Risorse\Contracts\MemberResources;
use App\Modules\Risorse\Contracts\ResourceError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Area soci: le risorse prenotabili online (campi, sale), le fasce libere, le prenotazioni del socio. */
final readonly class MemberResourcesController
{
    public function __construct(
        private MemberResources $resources,
        private CurrentMember $current,
        private MemberPage $memberPage,
        private OnlinePayments $payments,
        private Credits $credits,
    ) {}

    public function index(Request $request): Response
    {
        $list = $this->resources->available();
        $seasonal = $this->resources->seasonal($this->current->active());
        if ($list === [] && $seasonal === []) {
            abort(404);
        }
        $wanted = $request->string('risorsa')->toString();
        $chosen = null;
        foreach ($list as $r) {
            if ($r['id'] === $wanted) {
                $chosen = $r;
            }
        }
        $chosen ??= $list[0] ?? null;
        $today = now('Europe/Rome')->toDateString();
        $date = $request->string('giorno')->toString();
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && strtotime($date) !== false && $date >= $today ? $date : $today;

        return Inertia::render('AreaSoci/Risorse', [
            'member' => $this->memberPage->props(),
            'resources' => array_map(static fn (array $r): array => $r + ['fee_label' => Money::format($r['fee'])], $list),
            'chosen' => $chosen['id'] ?? null,
            'date' => $date,
            'today' => $today,
            'online' => $this->payments->providers() !== [],
            'slots' => $chosen === null ? [] : array_map(static fn (array $s): array => $s + ['price_label' => Money::format($s['price'])], $this->resources->slots($chosen['id'], $date)),
            'dayFree' => $chosen !== null && $chosen['typology'] === 'daily' ? $this->resources->dayFree($chosen['id'], $date) : null,
            // Risorse assegnate a stagione: il socio le chiede o entra in lista d'attesa (la segreteria assegna).
            'seasonal' => array_map(static fn (array $s): array => $s + ['fee_label' => Money::format($s['fee'])], $seasonal),
            'mine' => array_map(fn (array $x): array => $x + [
                'when' => $x['ends_at'] !== null && substr($x['starts_at'], 0, 10) === substr($x['ends_at'], 0, 10)
                    ? date('d/m/Y H:i', (int) strtotime($x['starts_at'])).'–'.date('H:i', (int) strtotime($x['ends_at']))
                    : 'dal '.date('d/m/Y', (int) strtotime($x['starts_at'])),
                'fee_label' => Money::format($x['fee']), 'due' => $x['credits_paid'] > 0 ? 0 : max(0, $x['fee'] - $x['paid']),
                'credits_label' => $x['credits_paid'] > 0 ? 'pagata con '.$this->credits->coinName()->n($x['credits_paid']) : null,
            ], $this->resources->mine([$this->current->active()])),
            // Moneta interna: nome plurale e saldo, o null se spenta.
            'coins' => $this->credits->enabled() ? ['plural' => $this->credits->coinName()->plural, 'singular' => $this->credits->coinName()->singular, 'balance' => $this->credits->coinName()->n($this->credits->balance($this->current->active()))] : null,
        ]);
    }

    public function book(Request $request, string $resource): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['nullable', 'date_format:H:i'],
            'units' => ['nullable', 'integer', 'between:1,48'],
            'guests' => ['nullable', 'string', 'max:500'],
            'pay_credits' => ['boolean'],
        ]));
        $guests = array_values(array_filter(array_map('trim', preg_split('/[\n,]/u', Input::optionalString($data, 'guests') ?? '') ?: []), static fn (string $g): bool => $g !== ''));
        try {
            $id = $this->resources->book($resource, $this->current->active(), [
                'date' => Input::string($data, 'date'), 'start' => Input::optionalString($data, 'start') ?? '',
                'units' => is_numeric($data['units'] ?? null) ? (int) $data['units'] : 1, 'guests' => $guests,
            ]);
            // «Prenota e paga in …»: se il pagamento non riesce la prenotazione appena fatta si annulla.
            if (Input::bool($data, 'pay_credits', false)) {
                $spent = $this->resources->payNewWithCredits($id, $this->current->active());

                return back()->with('status', 'Prenotazione registrata, pagata con '.$this->credits->coinName()->n($spent).'.');
            }
        } catch (ResourceError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $this->payments->providers() === [] ? 'Prenotazione registrata: si paga in segreteria.' : 'Prenotazione registrata: si paga in segreteria o da «Quote».');
    }

    public function waitlistJoin(string $resource): RedirectResponse
    {
        try {
            $message = $this->resources->waitlistJoin($resource, $this->current->active());
        } catch (ResourceError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    public function waitlistLeave(string $resource): RedirectResponse
    {
        try {
            $this->resources->waitlistLeave($resource, $this->current->active());
        } catch (ResourceError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Sei uscito dalla lista d\'attesa.');
    }

    /** Il QR d'ingresso di una prenotazione (risorse con l'ingresso con il QR), sulla stessa pagina del biglietto degli eventi. */
    public function ticket(string $reservation): Response
    {
        try {
            $t = $this->resources->ticket($reservation, $this->current->active());
        } catch (ResourceError) {
            abort(404);
        }
        $start = (int) strtotime($t['starts_at']);
        $end = $t['ends_at'] === null ? null : (int) strtotime($t['ends_at']);

        return Inertia::render('AreaSoci/Biglietto', [
            'member' => $this->memberPage->props(),
            'back' => ['href' => '/area/risorse', 'label' => 'Risorse'],
            'ticket' => [
                'activity' => $t['resource'], 'label' => date('d/m/Y', $start), 'start' => date('H:i', $start),
                'end' => $end !== null && date('Y-m-d', $end) === date('Y-m-d', $start) ? date('H:i', $end) : null, 'location' => null, 'code' => $t['code'], 'svg' => $t['svg'],
            ],
        ]);
    }

    public function cancel(string $reservation): RedirectResponse
    {
        try {
            $this->resources->cancel($reservation, $this->current->active());
        } catch (ResourceError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Prenotazione annullata.');
    }
}
