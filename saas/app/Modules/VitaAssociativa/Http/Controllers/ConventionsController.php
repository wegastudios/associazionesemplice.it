<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\Documenti\Contracts\Csv;
use App\Modules\VitaAssociativa\Rules\ConventionRules;
use App\Modules\VitaAssociativa\Services\ConventionService;
use App\Modules\VitaAssociativa\Services\LifeNotices;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Convenzioni per i soci: elenco, scadenze, categorie. */
final readonly class ConventionsController
{
    public function __construct(private ConventionService $service, private LifeNotices $notices) {}

    public function index(Request $request): Response
    {
        $category = $request->string('categoria')->toString();

        return Inertia::render('VitaAssociativa/Convenzioni', [
            'conventions' => $this->service->all($category),
            'expiring' => count($this->service->expiring()),
            'categories' => $this->service->categories(),
            'audiences' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(ConventionRules::audiences()), ConventionRules::audiences()),
            'memberTypes' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(ConventionRules::memberTypes()), ConventionRules::memberTypes()),
            'filters' => ['category' => $category],
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $this->service->save(null, $this->input($request));

            return back()->with('status', 'Convenzione registrata.');
        });
    }

    public function update(Request $request, string $convention): RedirectResponse
    {
        return self::attempt(function () use ($request, $convention): RedirectResponse {
            $this->service->save($convention, $this->input($request));

            return back()->with('status', 'Convenzione salvata.');
        });
    }

    public function archive(string $convention): RedirectResponse
    {
        return self::attempt(function () use ($convention): RedirectResponse {
            $this->service->setArchived($convention, true);

            return back()->with('status', 'Convenzione archiviata.');
        });
    }

    public function restore(string $convention): RedirectResponse
    {
        return self::attempt(function () use ($convention): RedirectResponse {
            $this->service->setArchived($convention, false);

            return back()->with('status', 'Convenzione riportata in elenco.');
        });
    }

    public function destroy(string $convention): RedirectResponse
    {
        return self::attempt(function () use ($convention): RedirectResponse {
            $this->service->delete($convention);

            return back()->with('status', 'Convenzione tolta.');
        });
    }

    /** Avvisa per email i soci a cui spetta, una volta sola. */
    public function announce(string $convention): RedirectResponse
    {
        return self::attempt(function () use ($convention): RedirectResponse {
            $n = $this->notices->announceConvention($convention);

            return back()->with('status', $n > 0 ? "Avviso mandato a {$n} soci." : 'Nessun avviso partito: nessun socio con un indirizzo email valido, o già avvisati.');
        });
    }

    public function categories(Request $request): RedirectResponse
    {
        $this->service->saveCategories($request->string('categories')->toString());

        return back()->with('status', 'Categorie salvate.');
    }

    public function csv(): HttpResponse
    {
        $rows = [];
        foreach ($this->service->all() as $c) {
            $rows[] = [$c['name'], $c['category'], $c['benefit'], $c['terms'], $c['valid_from'], $c['valid_to'], $c['status_label'], $c['address'], $c['phone'], $c['email'], $c['website'], $c['code']];
        }

        return response(
            Csv::build(['Nome', 'Categoria', 'Vantaggio', 'Condizioni', 'Dal', 'Al', 'Situazione', 'Indirizzo', 'Telefono', 'Email', 'Sito', 'Codice'], $rows),
            200,
            ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="convenzioni.csv"'],
        );
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $out = [];
        foreach (['name', 'category', 'benefit', 'terms', 'valid_from', 'valid_to', 'address', 'phone', 'email', 'website', 'audience', 'code'] as $key) {
            $out[$key] = $request->input($key);
        }
        $types = $request->input('types', []);
        $out['types'] = is_array($types) ? $types : [];
        $out['is_public'] = $request->boolean('is_public');

        return $out;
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
