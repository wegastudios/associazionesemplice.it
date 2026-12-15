<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Services\MinutePdf;
use App\Modules\VitaAssociativa\Services\MinuteService;
use App\Modules\VitaAssociativa\Services\MinuteSignatureService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Libro dei verbali: assemblee dei soci e consiglio direttivo, numerati per tipo e anno. */
final readonly class MinutesController
{
    public function __construct(private MinuteService $service, private MinuteSignatureService $signatures, private MinutePdf $pdf) {}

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

    public function print(string $minute): HttpResponse
    {
        $m = Str::isUuid($minute) ? Minute::query()->whereNull('deleted_at')->find($minute) : null;
        if ($m === null) {
            abort(404);
        }

        return response($this->pdf->render($m), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="verbale-'.$m->number_seq.'-'.$m->number_year.'.pdf"']);
    }

    public function upload(Request $request, string $minute): RedirectResponse
    {
        return self::attempt(function () use ($request, $minute): RedirectResponse {
            $file = $request->file('signed');
            if (! $file instanceof UploadedFile) {
                throw new InvalidArgumentException('Scegli il file del verbale firmato.');
            }
            $this->signatures->attach($minute, $file);

            return back()->with('status', 'Verbale firmato caricato.');
        });
    }

    public function removeSigned(string $minute): RedirectResponse
    {
        return self::attempt(function () use ($minute): RedirectResponse {
            $this->signatures->remove($minute);

            return back()->with('status', 'File firmato tolto: il verbale torna da firmare.');
        });
    }

    public function openSigned(string $minute): StreamedResponse
    {
        try {
            return $this->signatures->download($minute);
        } catch (InvalidArgumentException) {
            abort(404);
        }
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
