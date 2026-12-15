<?php

declare(strict_types=1);

namespace App\Modules\Sport\Http\Controllers;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Sport\Rules\SportWorkRules;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\WorkService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Lavoro sportivo: rapporti, compensi e riepilogo annuale. Regole da far controllare ai consulenti. */
final readonly class WorkController
{
    public function __construct(private WorkService $service) {}

    public function index(Request $request): Response
    {
        $today = AffiliationService::today();
        $year = self::year($request, $today);

        return Inertia::render('Sport/Lavoro', [
            'year' => $year,
            'contracts' => $this->service->contracts($today),
            'payments' => $this->service->payments($year),
            'summary' => $this->service->summary($year),
            'kinds' => $this->service->activeKinds(),
            'roles' => $this->service->activeRoles(),
            'kindLabels' => SportWorkRules::kinds(),
            'roleLabels' => $this->service->roleLabels(),
            'today' => $today,
            'canEdit' => $request->user()?->can('accounting.refund') ?? false,
        ]);
    }

    public function csv(Request $request): HttpResponse
    {
        $year = self::year($request, AffiliationService::today());
        $rows = [];
        foreach ($this->service->summary($year) as $r) {
            $rows[] = [$r['name'], Money::plain($r['other_cents']), Money::plain($r['gross_cents']), Money::plain($r['cumulative_cents']), Money::plain($r['exempt_cents']),
                Money::plain($r['taxable_cents']), Money::plain($r['contribution_base_cents']), Money::plain($r['withholding_cents']), Money::plain($r['net_cents'])];
        }
        $csv = Csv::build(['Percipiente', 'Altri compensi sportivi dichiarati', 'Compensi pagati', 'Totale dell\'anno', 'Parte esente', 'Parte imponibile',
            'Base contributiva', 'Ritenuta', 'Netto'], $rows);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"lavoro-sportivo-{$year}.csv\""]);
    }

    public function storeContract(Request $request): RedirectResponse
    {
        $d = Input::of($request->validate([
            'person_id' => ['required', 'uuid'], 'kind' => ['required', 'string'], 'role' => ['required', 'string'], 'role_detail' => ['nullable', 'string', 'max:120'],
            'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d'], 'fee_note' => ['nullable', 'string', 'max:255'],
        ]));

        return self::attempt(function () use ($d): RedirectResponse {
            $this->service->addContract(Input::string($d, 'person_id'), [
                'kind' => Input::string($d, 'kind'), 'role' => Input::string($d, 'role'), 'role_detail' => Input::optionalString($d, 'role_detail') ?? '',
                'starts_on' => Input::string($d, 'starts_on'), 'ends_on' => Input::optionalString($d, 'ends_on') ?? '', 'fee_note' => Input::optionalString($d, 'fee_note') ?? '',
            ]);

            return back()->with('status', 'Rapporto registrato.');
        });
    }

    public function deleteContract(string $contract): RedirectResponse
    {
        return self::attempt(function () use ($contract): RedirectResponse {
            $this->service->deleteContract($contract);

            return back()->with('status', 'Rapporto tolto.');
        });
    }

    public function communicate(Request $request, string $contract): RedirectResponse
    {
        $d = Input::of($request->validate(['on' => ['nullable', 'date_format:Y-m-d']]));

        return self::attempt(function () use ($contract, $d): RedirectResponse {
            $this->service->markCommunicated($contract, Input::optionalString($d, 'on'));

            return back()->with('status', 'Comunicazione aggiornata.');
        });
    }

    public function storePayment(Request $request): RedirectResponse
    {
        $d = Input::of($request->validate([
            'contract_id' => ['required', 'uuid'], 'paid_on' => ['required', 'date_format:Y-m-d'], 'amount' => ['required', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:255'],
        ]));

        return self::attempt(function () use ($d): RedirectResponse {
            $cents = Money::parse(Input::string($d, 'amount'));
            if ($cents === null) {
                throw new InvalidArgumentException('L\'importo non è valido.');
            }
            $this->service->addPayment(Input::string($d, 'contract_id'), Input::string($d, 'paid_on'), $cents, Input::optionalString($d, 'notes') ?? '');

            return back()->with('status', 'Compenso registrato.');
        });
    }

    public function deletePayment(string $payment): RedirectResponse
    {
        return self::attempt(function () use ($payment): RedirectResponse {
            $this->service->deletePayment($payment);

            return back()->with('status', 'Compenso tolto.');
        });
    }

    public function declareOther(Request $request): RedirectResponse
    {
        $year = $request->integer('year');
        $d = Input::of($request->validate(['person_id' => ['required', 'uuid'], 'year' => ['required', 'integer', 'between:2000,2100'], 'amount' => ['required', 'string', 'max:20'], 'signed_on' => ['required', 'date_format:Y-m-d']]));

        return self::attempt(function () use ($d, $year): RedirectResponse {
            $cents = Money::parse(Input::string($d, 'amount'));
            if ($cents === null) {
                throw new InvalidArgumentException('L\'importo non è valido.');
            }
            $this->service->declareOther(Input::string($d, 'person_id'), $year, $cents, AffiliationService::today(), Input::string($d, 'signed_on'));

            return back()->with('status', 'Dichiarazione registrata.');
        });
    }

    /** @param  Closure(): RedirectResponse  $action */
    private static function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }
    }

    private static function year(Request $request, string $today): int
    {
        $y = $request->integer('anno');

        return $y >= 2000 && $y <= 2100 ? $y : (int) substr($today, 0, 4);
    }
}
