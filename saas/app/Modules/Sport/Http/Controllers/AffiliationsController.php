<?php

declare(strict_types=1);

namespace App\Modules\Sport\Http\Controllers;

use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Sport\Rules\AffiliationRules;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\ReminderService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Affiliazioni dell'associazione agli enti e tessere dei soci presso gli enti. */
final readonly class AffiliationsController
{
    public function __construct(private AffiliationService $service, private ReminderService $reminders) {}

    public function affiliations(Request $request): Response
    {
        $body = $request->string('ente')->toString();
        $status = $request->string('stato')->toString();

        return Inertia::render('Sport/Affiliazioni', [
            'rows' => $this->service->affiliations($body, $status),
            'bodies' => self::bodies(),
            'statuses' => self::statuses(),
            'filters' => ['body' => $body, 'status' => $status],
            'reminders' => $this->reminders->enabled(),
            'defaultSeason' => AffiliationRules::defaultSeason(AffiliationService::today()),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function setReminders(Request $request): RedirectResponse
    {
        $this->reminders->setEnabled($request->boolean('on'));

        return back()->with('status', $request->boolean('on') ? 'Promemoria email accesi.' : 'Promemoria email spenti.');
    }

    public function storeAffiliation(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $this->service->saveAffiliation(null, $this->affiliationInput($request));

            return back()->with('status', 'Affiliazione aggiunta.');
        });
    }

    public function updateAffiliation(Request $request, string $affiliation): RedirectResponse
    {
        return self::attempt(function () use ($request, $affiliation): RedirectResponse {
            $this->service->saveAffiliation($affiliation, $this->affiliationInput($request));

            return back()->with('status', 'Affiliazione salvata.');
        });
    }

    public function deleteAffiliation(string $affiliation): RedirectResponse
    {
        return self::attempt(function () use ($affiliation): RedirectResponse {
            $this->service->deleteAffiliation($affiliation);

            return back()->with('status', 'Affiliazione tolta.');
        });
    }

    /** File per i portali degli enti, con gli stessi filtri dell'elenco delle tessere. Contiene dati personali: solo a chi può esportare l'anagrafica (people.export). */
    public function portalCsv(Request $request): HttpResponse
    {
        $rows = $this->service->portalRows(['body' => $request->string('ente')->toString(), 'season' => $request->string('stagione')->toString(), 'status' => $request->string('stato')->toString()]);
        $header = array_shift($rows) ?? [];

        return response(Csv::build($header, $rows), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="tessere-per-i-portali.csv"']);
    }

    public function cards(Request $request): Response
    {
        $filters = ['body' => $request->string('ente')->toString(), 'season' => $request->string('stagione')->toString(), 'status' => $request->string('stato')->toString()];

        return Inertia::render('Sport/Tessere', [
            'rows' => $this->service->cards($filters),
            'bodies' => self::bodies(),
            'statuses' => self::statuses(),
            'seasons' => $this->service->seasons(),
            'activities' => $this->service->activities(),
            'filters' => $filters,
            'defaultSeason' => AffiliationRules::defaultSeason(AffiliationService::today()),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'canExport' => $request->user()?->can('people.export') ?? false,
        ]);
    }

    public function storeCard(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['person_id' => ['required', 'uuid']]));

        return self::attempt(function () use ($request, $data): RedirectResponse {
            $this->service->addCard(Input::string($data, 'person_id'), $this->cardInput($request));

            return back()->with('status', 'Tessera aggiunta.');
        });
    }

    public function storeCardsForAll(Request $request): RedirectResponse
    {
        return self::attempt(function () use ($request): RedirectResponse {
            $r = $this->service->addCardsForAllActive($this->cardInput($request));
            $skipped = $r['skipped'] > 0 ? " ({$r['skipped']} avevano già la tessera)" : '';

            return back()->with('status', "Tessere create: {$r['created']}{$skipped}.");
        });
    }

    public function storeCardsForActivity(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['activity_id' => ['required', 'uuid']]));

        return self::attempt(function () use ($request, $data): RedirectResponse {
            $r = $this->service->addCardsForActivity(Input::string($data, 'activity_id'), $this->cardInput($request));
            $skipped = $r['skipped'] > 0 ? " ({$r['skipped']} saltati: avevano già la tessera o non sono soci attivi)" : '';

            return back()->with('status', "Tessere create: {$r['created']}{$skipped}.");
        });
    }

    public function updateCard(Request $request, string $card): RedirectResponse
    {
        return self::attempt(function () use ($request, $card): RedirectResponse {
            $this->service->updateCard($card, [
                'card_number' => $request->input('card_number', ''), 'card_type' => $request->input('card_type', ''),
                'issued_on' => $request->input('issued_on'), 'expires_on' => $request->input('expires_on'),
            ]);

            return back()->with('status', 'Tessera salvata.');
        });
    }

    public function deleteCard(string $card): RedirectResponse
    {
        return self::attempt(function () use ($card): RedirectResponse {
            $this->service->deleteCard($card);

            return back()->with('status', 'Tessera tolta.');
        });
    }

    /** @return array<string, mixed> */
    private function affiliationInput(Request $request): array
    {
        return self::pick($request, ['body', 'body_label', 'code', 'disciplines', 'season', 'expires_on', 'cost']);
    }

    /** @return array<string, mixed> */
    private function cardInput(Request $request): array
    {
        return self::pick($request, ['body', 'body_label', 'card_number', 'card_type', 'season', 'issued_on', 'expires_on', 'cost']);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function pick(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $request->input($key);
        }

        return $out;
    }

    /** @return list<array{value: string, label: string}> */
    private static function bodies(): array
    {
        return array_map(static fn (string $k, string $v): array => ['value' => $k, 'label' => $v], array_keys(AffiliationRules::bodies()), AffiliationRules::bodies());
    }

    /** @return list<array{value: string, label: string}> */
    private static function statuses(): array
    {
        return array_map(static fn (string $s): array => ['value' => $s, 'label' => Expiry::label($s)], [Expiry::VALID, Expiry::EXPIRING, Expiry::EXPIRED]);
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
