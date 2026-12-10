<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\Documenti\Contracts\Csv;
use App\Modules\VitaAssociativa\Rules\DocumentRules;
use App\Modules\VitaAssociativa\Services\DocumentService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Archivio documenti: statuto, regolamenti, verbali firmati, moduli. */
final readonly class DocumentsController
{
    public function __construct(private DocumentService $service) {}

    public function index(Request $request): Response
    {
        $category = $request->string('categoria')->toString();

        return Inertia::render('VitaAssociativa/Documenti', [
            'documents' => $this->service->all($category),
            'categories' => $this->service->categories(),
            'visibilities' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(DocumentRules::visibilities()), DocumentRules::visibilities()),
            'filters' => ['category' => $category],
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $this->service->save(null, $this->input($request), self::upload($request));

            return back()->with('status', 'Documento caricato.');
        });
    }

    /** POST (non PUT): un modulo con file non viaggia in PUT. */
    public function update(Request $request, string $document): RedirectResponse
    {
        return self::attempt(function () use ($request, $document): RedirectResponse {
            $this->service->save($document, $this->input($request), self::upload($request));

            return back()->with('status', 'Documento salvato.');
        });
    }

    public function destroy(string $document): RedirectResponse
    {
        return self::attempt(function () use ($document): RedirectResponse {
            $this->service->delete($document);

            return back()->with('status', 'Documento tolto.');
        });
    }

    public function open(string $document): StreamedResponse
    {
        try {
            return $this->service->download($document);
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }

    public function csv(): HttpResponse
    {
        $rows = [];
        foreach ($this->service->all() as $d) {
            $rows[] = [$d['title'], $d['category'], $d['doc_date'], $d['visibility_label'], $d['description'], $d['file_name'], $d['size']];
        }

        return response(Csv::build(['Titolo', 'Categoria', 'Data', 'Chi lo vede', 'Descrizione', 'File', 'Dimensione'], $rows), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="documenti.csv"']);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $out = [];
        foreach (['title', 'category', 'doc_date', 'visibility', 'description'] as $key) {
            $out[$key] = $request->input($key);
        }

        return $out;
    }

    private static function upload(Request $request): ?UploadedFile
    {
        $f = $request->file('file');

        return $f instanceof UploadedFile ? $f : null;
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
