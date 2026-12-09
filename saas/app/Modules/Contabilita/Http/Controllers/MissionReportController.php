<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Advanced\MissionReport;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pagina «Relazione di missione» (Mod. C, titolare 9/12/2026): il modello da compilare, punto per punto, per anno
 * fiscale. La vede chi vede la contabilità, la scrive chi la cambia; con l'anno chiuso si legge soltanto.
 */
final readonly class MissionReportController
{
    public function __construct(private MissionReport $report) {}

    public function index(Request $request): Response
    {
        $years = $this->report->years();
        $asked = $request->integer('anno');
        $year = in_array($asked, $years, true) ? $asked : ($years[0] ?? (int) now('Europe/Rome')->format('Y'));
        $texts = $this->report->texts($year);
        $sections = [];
        foreach (MissionReport::SECTIONS as $key => [$title, $hint]) {
            $sections[] = ['key' => $key, 'title' => $title, 'hint' => $hint, 'body' => $texts[$key]];
        }

        return Inertia::render('Contabilita/RelazioneMissione', [
            'year' => $year,
            'years' => $years,
            'sections' => $sections,
            'closed' => $this->report->closed($year),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'maxLength' => MissionReport::MAX_LENGTH,
        ]);
    }

    public function save(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate(['texts' => ['required', 'array'], 'texts.*' => ['nullable', 'string', 'max:'.MissionReport::MAX_LENGTH]]));
        $texts = [];
        $raw = Input::raw($data, 'texts');
        foreach (is_array($raw) ? $raw : [] as $key => $body) {
            if (is_string($key)) {
                $texts[$key] = is_string($body) ? $body : '';
            }
        }
        try {
            $this->report->save($year, $texts);
        } catch (LedgerError $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Relazione di missione salvata.');
    }
}
