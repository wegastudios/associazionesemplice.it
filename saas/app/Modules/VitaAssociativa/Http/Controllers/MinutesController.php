<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\VitaAssociativa\Services\MinuteService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Libro dei verbali: assemblee dei soci e consiglio direttivo, numerati per tipo e anno. */
final readonly class MinutesController
{
    public function __construct(private MinuteService $service) {}

    public function index(Request $request): Response
    {
        $kind = $request->string('tipo')->toString();
        $year = $request->integer('anno');

        return Inertia::render('VitaAssociativa/Verbali', [
            'rows' => $this->service->all($kind === '' ? null : $kind, $year > 0 ? $year : null),
            'kinds' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(MinuteService::KINDS), MinuteService::KINDS),
            'years' => $this->service->years(),
            'filters' => ['kind' => $kind, 'year' => $year > 0 ? $year : null],
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $uid = $request->user()?->getAuthIdentifier();
            $this->service->save(null, $this->input($request), is_string($uid) ? $uid : null);

            return back()->with('status', 'Verbale registrato.');
        });
    }

    public function update(Request $request, string $minute): RedirectResponse
    {
        return self::attempt(function () use ($request, $minute): RedirectResponse {
            $this->service->save($minute, $this->input($request));

            return back()->with('status', 'Verbale salvato.');
        });
    }

    public function destroy(string $minute): RedirectResponse
    {
        return self::attempt(function () use ($minute): RedirectResponse {
            $this->service->delete($minute);

            return back()->with('status', 'Verbale tolto dal libro. Il suo numero non verrà riusato.');
        });
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $out = [];
        foreach (['kind', 'meeting_date', 'place', 'title', 'attendees', 'agenda', 'body', 'approved_on'] as $key) {
            $out[$key] = $request->input($key);
        }

        return $out;
    }

    /**
     * Un errore di regola diventa un messaggio sul modulo, non una pagina di errore.
     *
     * @param  Closure(): RedirectResponse  $action
     */
    private static function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }
    }
}
