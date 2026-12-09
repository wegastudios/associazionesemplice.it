<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\VitaAssociativa\Rules\AssemblyRules;
use App\Modules\VitaAssociativa\Services\AssemblyService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Assemblee dei soci: registro, convocazione, presenze, deleghe, chiusura e verbale collegato. */
final readonly class AssembliesController
{
    public function __construct(private AssemblyService $service) {}

    public function index(Request $request): Response
    {
        return Inertia::render('VitaAssociativa/Assemblee', [
            'rows' => $this->service->all(),
            'kinds' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(AssemblyRules::kinds()), AssemblyRules::kinds()),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function show(Request $request, string $assembly): Response
    {
        $a = $this->service->find($assembly);
        abort_if($a === null, 404);
        $row = AssemblyService::row($a);

        return Inertia::render('VitaAssociativa/Assemblea', [
            'assembly' => $row,
            'kinds' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(AssemblyRules::kinds()), AssemblyRules::kinds()),
            'tally' => $this->service->tally($assembly),
            'people' => $this->service->eligiblePeople(),
            'presentIds' => $this->service->presentIds($assembly),
            'proxies' => $this->service->proxies($assembly),
            'pendingProxies' => $this->service->pendingProxies($assembly),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $uid = $request->user()?->getAuthIdentifier();
            $a = $this->service->save(null, $this->input($request), is_string($uid) ? $uid : null);

            return to_route('life.assemblies.show', ['assembly' => $a->id])->with('status', 'Assemblea creata in bozza.');
        });
    }

    public function update(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $this->service->save($assembly, $this->input($request));

            return back()->with('status', 'Assemblea salvata.');
        });
    }

    public function destroy(string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($assembly): RedirectResponse {
            $this->service->delete($assembly);

            return to_route('life.assemblies')->with('status', 'Assemblea tolta dal registro.');
        });
    }

    public function convene(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $r = $this->service->convene($assembly, $request->boolean('send', true));
            $msg = 'Assemblea convocata.';
            if ($request->boolean('send', true)) {
                $msg .= ' Avvisi inviati: '.$r['sent'].($r['no_email'] > 0 ? '; senza email: '.$r['no_email'] : '').'.';
            }
            if ($r['warning'] !== '') {
                $msg .= ' '.$r['warning'];
            }

            return back()->with('status', $msg);
        });
    }

    public function state(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $this->service->move($assembly, $request->string('to')->toString());

            return back()->with('status', 'Stato aggiornato.');
        });
    }

    public function attendance(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $ids = array_values(array_filter($request->array('present'), 'is_string'));
            $n = $this->service->setAttendance($assembly, $ids);

            return back()->with('status', 'Presenze registrate: '.$n.'.');
        });
    }

    public function addProxy(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $uid = $request->user()?->getAuthIdentifier();
            $this->service->addProxy($assembly, $request->string('delegator_id')->toString(), $request->string('delegate_id')->toString(), true, is_string($uid) ? $uid : null);

            return back()->with('status', 'Delega registrata.');
        });
    }

    public function removeProxy(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $this->service->revokeProxy($assembly, $request->string('delegator_id')->toString());

            return back()->with('status', 'Delega tolta.');
        });
    }

    public function hold(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $t = $this->service->hold($assembly, $request->integer('call'));

            return back()->with('status', 'Assemblea chiusa come svolta. '.AssemblyRules::summaryLine($t['eligible'], $t['present'], $t['proxies'], $t['quorum'], $t['call']));
        });
    }

    public function minutes(Request $request, string $assembly): RedirectResponse
    {
        return self::attempt(function () use ($request, $assembly): RedirectResponse {
            $uid = $request->user()?->getAuthIdentifier();
            $this->service->createMinutes($assembly, is_string($uid) ? $uid : null);

            return to_route('life.minutes')->with('status', 'Verbale creato e collegato all\'assemblea.');
        });
    }

    public function sheet(string $assembly): HttpResponse
    {
        abort_if($this->service->find($assembly) === null, 404);
        $out = fopen('php://temp', 'r+');
        abort_if($out === false, 500);
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($this->service->sheet($assembly) as $line) {
            fputcsv($out, $line, ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="foglio-presenze.csv"']);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $out = [];
        foreach (['kind', 'title', 'first_call_at', 'second_call_at', 'place', 'agenda', 'quorum_first', 'quorum_second'] as $key) {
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
