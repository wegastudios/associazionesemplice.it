<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\Documenti\Contracts\Csv;
use App\Modules\VitaAssociativa\Rules\LoanRules;
use App\Modules\VitaAssociativa\Services\InventoryService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Inventario dei beni e prestiti a soci e volontari. */
final readonly class InventoryController
{
    public function __construct(private InventoryService $service) {}

    public function index(Request $request): Response
    {
        $q = $request->string('q')->toString();
        $category = $request->string('categoria')->toString();

        return Inertia::render('VitaAssociativa/Inventario', [
            'items' => $this->service->items($q, $category),
            'loans' => $this->service->loans(null, null, true),
            'overdue' => count($this->service->overdue()),
            'categories' => $this->service->categories(),
            'states' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(LoanRules::itemStates()), LoanRules::itemStates()),
            'people' => $this->service->borrowers(),
            'filters' => ['q' => $q, 'category' => $category],
            'today' => now('Europe/Rome')->toDateString(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function storeItem(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $this->service->saveItem(null, $this->itemInput($request));

            return back()->with('status', 'Bene registrato.');
        });
    }

    public function updateItem(Request $request, string $item): RedirectResponse
    {
        return self::attempt(function () use ($request, $item): RedirectResponse {
            $this->service->saveItem($item, $this->itemInput($request));

            return back()->with('status', 'Bene salvato.');
        });
    }

    public function destroyItem(string $item): RedirectResponse
    {
        return self::attempt(function () use ($item): RedirectResponse {
            $this->service->deleteItem($item);

            return back()->with('status', 'Bene tolto dall\'inventario.');
        });
    }

    public function lend(Request $request, string $item): RedirectResponse
    {
        return self::attempt(function () use ($request, $item): RedirectResponse {
            $uid = $request->user()?->getAuthIdentifier();
            $this->service->lend(
                $item, $request->string('person_id')->toString(), $request->integer('quantity', 1), $request->string('lent_on')->toString(),
                $request->string('due_on')->toString(), $request->string('notes')->toString(), is_string($uid) ? $uid : null,
            );

            return back()->with('status', 'Prestito registrato.');
        });
    }

    public function returnLoan(Request $request, string $loan): RedirectResponse
    {
        return self::attempt(function () use ($request, $loan): RedirectResponse {
            $this->service->returnLoan($loan, $request->string('returned_on')->toString(), $request->string('notes')->toString(), $request->string('state')->toString());

            return back()->with('status', 'Rientro registrato.');
        });
    }

    public function itemsCsv(): HttpResponse
    {
        $rows = [];
        foreach ($this->service->items() as $i) {
            $rows[] = [$i['code'], $i['name'], $i['category'], $i['quantity'], $i['out'], $i['state_label'], $i['location'], $i['value'], $i['purchased_on'], $i['notes']];
        }

        return self::csv('inventario', Csv::build(['Codice', 'Nome', 'Categoria', 'Quantità', 'In prestito', 'Stato', 'Ubicazione', 'Valore', 'Acquistato il', 'Note'], $rows));
    }

    public function loansCsv(): HttpResponse
    {
        $rows = [];
        foreach ($this->service->loans() as $l) {
            $rows[] = [$l['item_name'], $l['item_code'], $l['person_name'], $l['quantity'], $l['lent_on'], $l['due_on'], $l['returned_on'], $l['status_label'], $l['notes_out'], $l['notes_in']];
        }

        return self::csv('prestiti', Csv::build(['Bene', 'Codice', 'Persona', 'Pezzi', 'Uscita', 'Rientro previsto', 'Rientrato il', 'Situazione', 'Note all\'uscita', 'Note al rientro'], $rows));
    }

    private static function csv(string $name, string $body): HttpResponse
    {
        return response($body, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.csv"']);
    }

    /** @return array<string, mixed> */
    private function itemInput(Request $request): array
    {
        $out = [];
        foreach (['name', 'category', 'code', 'quantity', 'state', 'location', 'value', 'purchased_on', 'notes'] as $key) {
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
