<?php

declare(strict_types=1);

namespace App\Modules\Sport\Http\Controllers;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Input;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\ReimbursementService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Registro dei rimborsi forfettari ai volontari sportivi (fuori dai calcoli). Da far controllare ai consulenti. */
final readonly class ReimbursementController
{
    public function __construct(private ReimbursementService $service) {}

    public function index(Request $request): Response
    {
        $today = AffiliationService::today();
        $y = $request->integer('anno');
        $year = $y >= 2000 && $y <= 2100 ? $y : (int) substr($today, 0, 4);

        return Inertia::render('Sport/Rimborsi', [
            'year' => $year,
            'rows' => $this->service->rows($year),
            'today' => $today,
            'canEdit' => $request->user()?->can('accounting.refund') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = Input::of($request->validate([
            'person_id' => ['required', 'uuid'], 'paid_on' => ['required', 'date_format:Y-m-d'], 'event_name' => ['required', 'string', 'max:120'],
            'resolution' => ['nullable', 'string', 'max:120'], 'amount' => ['required', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:255'],
        ]));

        return self::attempt(function () use ($d): RedirectResponse {
            $cents = Money::parse(Input::string($d, 'amount'));
            if ($cents === null) {
                throw new InvalidArgumentException('L\'importo non è valido.');
            }
            $this->service->add(Input::string($d, 'person_id'), Input::string($d, 'paid_on'), Input::string($d, 'event_name'),
                Input::optionalString($d, 'resolution') ?? '', $cents, Input::optionalString($d, 'notes') ?? '');

            return back()->with('status', 'Rimborso registrato.');
        });
    }

    public function delete(string $reimbursement): RedirectResponse
    {
        return self::attempt(function () use ($reimbursement): RedirectResponse {
            $this->service->delete($reimbursement);

            return back()->with('status', 'Rimborso tolto.');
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
}
