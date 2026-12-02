<?php

declare(strict_types=1);

namespace App\Modules\Sport\Http\Controllers;

use App\Modules\Core\Contracts\Input;
use App\Modules\Sport\Services\SportCatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Gli sport dell'associazione: l'elenco CONI di base, modificabile. */
final readonly class DisciplinesController
{
    public function __construct(private SportCatalogService $catalog) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Sport/Discipline', [
            'sports' => $this->catalog->sports(),
            'isDefault' => $this->catalog->isDefault(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function add(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['text' => ['required', 'string', 'max:4000']]));
        $n = $this->catalog->add(Input::string($data, 'text'));

        return back()->with('status', $n === 0 ? 'Nessuno sport nuovo: erano già nell\'elenco.' : ($n === 1 ? 'Aggiunto 1 sport.' : "Aggiunti {$n} sport."));
    }

    public function remove(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['sport' => ['required', 'string', 'max:60']]));
        $this->catalog->remove(Input::string($data, 'sport'));

        return back()->with('status', 'Sport tolto dall\'elenco. Le attività che lo usano lo tengono.');
    }

    public function reset(): RedirectResponse
    {
        $this->catalog->reset();

        return back()->with('status', 'Elenco riportato a quello di base del CONI.');
    }
}
