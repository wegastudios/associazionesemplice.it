<?php

declare(strict_types=1);

namespace App\Modules\Sport\Http\Controllers;

use App\Modules\Core\Contracts\Input;
use App\Modules\Sport\Rules\InsuranceRules;
use App\Modules\Sport\Services\InsuranceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Assicurazioni dei volontari: registro con lo stato di copertura e polizze. */
final readonly class InsuranceController
{
    public function __construct(private InsuranceService $service) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Sport/Assicurazioni', [
            'rows' => $this->service->register(),
            'counts' => $this->service->counts(),
            'labels' => InsuranceRules::statusLabels(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = Input::of($request->validate([
            'person_id' => ['required', 'uuid'], 'company' => ['required', 'string', 'max:120'], 'policy_no' => ['nullable', 'string', 'max:80'],
            'valid_from' => ['required', 'date_format:Y-m-d'], 'valid_to' => ['required', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:255'],
        ]));
        try {
            $this->service->add(Input::string($d, 'person_id'), Input::string($d, 'company'), Input::optionalString($d, 'policy_no') ?? '',
                Input::string($d, 'valid_from'), Input::string($d, 'valid_to'), Input::optionalString($d, 'notes') ?? '');
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        return back()->with('status', 'Polizza registrata.');
    }

    public function delete(string $policy): RedirectResponse
    {
        try {
            $this->service->delete($policy);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        return back()->with('status', 'Polizza tolta.');
    }
}
