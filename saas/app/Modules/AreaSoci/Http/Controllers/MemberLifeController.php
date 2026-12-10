<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Core\Contracts\Input;
use App\Modules\VitaAssociativa\Contracts\MemberLife;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Area soci: «Vita associativa» (add-on association_life): assemblee con delega online, votazioni e sondaggi, convenzioni
 * e documenti per i soci. Con l'add-on spento o non comprato la pagina non c'è (404). Le regole stanno nel modulo
 * Vita associativa; qui solo la pagina e il collegamento alla scheda aperta.
 */
final readonly class MemberLifeController
{
    public function __construct(private MemberLife $life, private CurrentMember $current, private MemberPage $memberPage) {}

    public function index(): Response
    {
        $this->enabled();
        $person = $this->current->active();

        return Inertia::render('AreaSoci/Vita', [
            'member' => $this->memberPage->props(),
            'assemblies' => $this->life->assemblies($person),
            'polls' => $this->life->polls($person),
            'conventions' => $this->life->conventions($person),
            'documents' => $this->life->documents($person),
        ]);
    }

    public function delegate(Request $request, string $assembly): RedirectResponse
    {
        $this->enabled();
        $to = Input::string(Input::of($request->validate(['delegate' => ['required', 'string', 'max:120']])), 'delegate');

        return $this->attempt(function () use ($assembly, $to): RedirectResponse {
            $done = $this->life->delegate($assembly, $this->current->active(), $to);

            return back()->with('status', $done ? 'Delega registrata.' : 'Nome non trovato: la segreteria controlla la tua delega e la registra se è tutto in regola.');
        });
    }

    public function revoke(string $assembly): RedirectResponse
    {
        $this->enabled();

        return $this->attempt(function () use ($assembly): RedirectResponse {
            $this->life->revokeDelegation($assembly, $this->current->active());

            return back()->with('status', 'Delega revocata.');
        });
    }

    public function vote(Request $request, string $poll): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['choices' => ['required', 'array', 'min:1', 'max:50'], 'choices.*' => ['required', 'uuid']]));
        $raw = Input::raw($data, 'choices');
        $choices = [];
        foreach (is_array($raw) ? $raw : [] as $c) {
            $choices[] = is_string($c) ? $c : '';
        }

        return $this->attempt(function () use ($poll, $choices): RedirectResponse {
            $this->life->vote($poll, $this->current->active(), $choices);

            return back()->with('status', 'Il tuo voto è stato registrato.');
        });
    }

    public function logo(string $convention): StreamedResponse
    {
        $this->enabled();
        try {
            return $this->life->conventionLogo($convention, $this->current->active());
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }

    public function document(string $document): StreamedResponse
    {
        $this->enabled();
        try {
            return $this->life->openDocument($document, $this->current->active());
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }

    private function enabled(): void
    {
        abort_unless($this->life->enabled(), 404);
    }

    /** @param  Closure(): RedirectResponse  $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['life' => $e->getMessage()]);
        }
    }
}
