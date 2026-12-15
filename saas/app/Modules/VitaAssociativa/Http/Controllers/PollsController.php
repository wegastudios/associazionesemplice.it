<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\VitaAssociativa\Rules\PollRules;
use App\Modules\VitaAssociativa\Services\PollReport;
use App\Modules\VitaAssociativa\Services\PollService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Votazioni e sondaggi dei soci: la segreteria li prepara e ne legge i risultati. Il voto dei soci è nell'area soci. */
final readonly class PollsController
{
    public function __construct(private PollService $service, private Activities $activities, private PollReport $report) {}

    public function index(Request $request): Response
    {
        return Inertia::render('VitaAssociativa/Votazioni', [
            'rows' => $this->service->all(),
            'kinds' => self::pairs(PollRules::kinds()),
            'audiences' => self::pairs(PollRules::audiences()),
            'activities' => $this->activities->options(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function show(Request $request, string $poll): Response
    {
        $p = $this->service->find($poll);
        abort_if($p === null, 404);

        $row = $this->service->row($p);
        $results = $this->service->results($poll, true);
        $hidden = PollReport::hidden($row['secret'], $row['status']);
        if ($hidden) { // voto segreto ancora aperto: niente conteggi né nomi
            $results = ['options' => [], 'winners' => [], 'total' => 0] + $results;
        }

        return Inertia::render('VitaAssociativa/Votazione', [
            'poll' => $row,
            'options' => array_map(static fn (array $o): array => $hidden ? ['votes' => 0] + $o : $o, $this->service->options($poll)),
            'hidden' => $hidden,
            'results' => $results,
            'voters' => $hidden ? [] : $this->service->voterNames($poll),
            'kinds' => self::pairs(PollRules::kinds()),
            'audiences' => self::pairs(PollRules::audiences()),
            'activities' => $this->activities->options(),
            'locked' => $this->service->voteCount($poll) > 0,
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $uid = $request->user()?->getAuthIdentifier();
            $p = $this->service->save(null, $this->input($request), is_string($uid) ? $uid : null);

            return to_route('life.polls.show', ['poll' => $p->id])->with('status', 'Votazione creata.');
        });
    }

    public function update(Request $request, string $poll): RedirectResponse
    {
        return self::attempt(function () use ($request, $poll): RedirectResponse {
            $this->service->save($poll, $this->input($request));

            return back()->with('status', 'Votazione salvata.');
        });
    }

    public function destroy(string $poll): RedirectResponse
    {
        return self::attempt(function () use ($poll): RedirectResponse {
            $this->service->delete($poll);

            return to_route('life.polls')->with('status', 'Votazione tolta dal registro.');
        });
    }

    public function pdf(string $poll): HttpResponse
    {
        return $this->download($poll, 'pdf', 'application/pdf');
    }

    public function csv(string $poll): HttpResponse
    {
        return $this->download($poll, 'csv', 'text/csv; charset=UTF-8');
    }

    private function download(string $poll, string $format, string $type): HttpResponse
    {
        $p = Str::isUuid($poll) ? $this->service->find($poll) : null;
        if ($p === null) {
            abort(404);
        }
        try {
            $body = $format === 'pdf' ? $this->report->pdf($p) : $this->report->csv($p);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return response($body, 200, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="risultati-votazione.'.$format.'"']);
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{value: string, label: string}>
     */
    private static function pairs(array $map): array
    {
        return array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys($map), $map);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $out = [];
        foreach (['kind', 'title', 'question', 'opens_at', 'closes_at', 'options', 'max_choices', 'audience', 'activity_id'] as $key) {
            $out[$key] = $request->input($key);
        }
        foreach (['multiple', 'secret', 'show_results', 'notify'] as $key) {
            $out[$key] = $request->boolean($key);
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
