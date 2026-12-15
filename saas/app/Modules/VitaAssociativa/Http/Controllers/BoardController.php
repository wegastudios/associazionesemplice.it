<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\VitaAssociativa\Services\BoardService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Consiglio direttivo: chi ha quale carica. */
final readonly class BoardController
{
    public function __construct(private BoardService $service) {}

    public function index(Request $request): Response
    {
        return Inertia::render('VitaAssociativa/Direttivo', [
            'roster' => $this->service->roster(),
            'roles' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(BoardService::ROLES), BoardService::ROLES),
            'councillors' => $this->service->councillors(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function assign(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $this->service->assign($request->string('person_id')->toString(), $request->string('role')->toString());

            return back()->with('status', 'Carica assegnata.');
        });
    }

    public function remove(string $person): RedirectResponse
    {
        $this->service->remove($person);

        return back()->with('status', 'Carica tolta.');
    }

    public function seats(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $this->service->setCouncillors($request->integer('councillors', -1));

            return back()->with('status', 'Numero dei consiglieri salvato.');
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
