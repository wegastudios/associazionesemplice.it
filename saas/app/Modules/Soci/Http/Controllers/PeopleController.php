<?php

declare(strict_types=1);

namespace App\Modules\Soci\Http\Controllers;

use App\Modules\Attivita\Contracts\PersonActivities;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\MemberReceipts;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\PersonDataFile;
use App\Modules\Soci\Contracts\CertificateKind;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Models\MemberLevel;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\Age;
use App\Modules\Soci\Services\CertificateService;
use App\Modules\Soci\Services\ConsentService;
use App\Modules\Soci\Services\GuardianService;
use App\Modules\Soci\Services\MemberLimit;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\Soci\Services\PeopleService;
use App\Modules\Soci\Services\PersonDeletion;
use App\Modules\Soci\Services\SuspensionService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Anagrafica e tesseramento nel gestionale. */
final readonly class PeopleController
{
    public function __construct(
        private PeopleService $people,
        private MembershipService $memberships,
        private Ledger $ledger,
        private OrgSettings $settings,
        private GuardianService $guardians,
        private CertificateService $certificates,
        private ConsentService $consents,
        private MemberLimit $limit,
        private AuditLog $audit,
        private PersonDeletion $deletion,
        private PersonActivities $history,
        private MemberReceipts $receipts,
        private AnnualStatements $statements,
    ) {}

    /** @return array{state: string, message: string}|null avviso sul limite di soci, solo da quando serve */
    private function limitNotice(): ?array
    {
        $status = $this->limit->status();

        return in_array($status['state'], ['warn', 'tolerance', 'blocked'], true)
            ? ['state' => $status['state'], 'message' => $status['message']]
            : null;
    }

    public function index(Request $request): Response
    {
        $q = $request->string('q')->toString();
        $type = $request->string('tipo')->toString();
        $query = $this->people->search($q)->orderBy('last_name')->orderBy('first_name')->orderBy('id');
        if (MemberType::tryFrom($type) !== null) {
            $query->where('type', $type);
        }
        $status = $request->string('stato')->toString();
        if ($status === 'in_regola') {
            $query->whereIn('id', $this->memberships->activeSubquery());
        } elseif ($status === 'da_rinnovare') {
            $query->whereNull('left_on')->whereIn('type', ['ordinary', 'volunteer'])->whereNotIn('id', $this->memberships->activeSubquery());
        } elseif ($status === 'usciti') {
            $query->whereNotNull('left_on');
        }
        $page = $query->cursorPaginate(50, ['id', 'first_name', 'last_name', 'email', 'card_number', 'type', 'left_on'])->withQueryString();
        $active = $this->memberships->activeAmong(array_values(array_map(static fn (Person $p): string => $p->id, $page->items())));

        // Ricerca e filtri ricaricano solo q, type, status, rows, next e prev (Elenco.vue): quello che non dipende dal
        // filtro è una funzione, calcolata solo al caricamento intero della pagina.
        return Inertia::render('Soci/Elenco', [
            'q' => $q,
            'type' => $type,
            'status' => $status,
            'types' => self::types(...),
            'year' => fn (): string => $this->memberships->membershipYear()->label(),
            'rows' => collect($page->items())->map(fn (Person $p): array => [
                'id' => $p->id,
                'name' => $p->last_name.' '.$p->first_name,
                'email' => $p->email,
                'card' => $p->card_number,
                'type' => $p->type->label(),
                'left' => $p->left_on !== null,
                'active' => in_array($p->id, $active, true),
            ])->values(),
            'next' => $page->nextPageUrl(),
            'prev' => $page->previousPageUrl(),
            'activeCount' => fn (): int => $this->memberships->activeCount(),
            'limit' => $this->limitNotice(...),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'canExport' => $request->user()?->can('people.export') ?? false,
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form(null, $request);
    }

    public function show(Request $request, string $person): Response
    {
        return $this->form(Person::query()->findOrFail($person), $request);
    }

    /**
     * Il fascicolo JSON dei dati di una persona per la richiesta di accesso (art. 15 GDPR; dal Privacy::export del plugin).
     * I certificati medici solo per chi vede i dati sanitari. Ogni scarico va nel registro delle azioni.
     */
    public function personalData(Request $request, string $person, PersonDataFile $file): HttpResponse
    {
        $p = Person::query()->findOrFail($person);
        $data = $file->export($p->id);
        if ($request->user()?->can('health.view') !== true) {
            unset($data['certificati_medici']);
        }
        $this->audit->record('privacy.exported', 'app.people', $p->id, []);

        return new HttpResponse(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="dati-personali-'.now()->format('Y-m-d').'.json"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->attempt(function () use ($data): RedirectResponse {
            $person = $this->people->create($data);

            return redirect()->route('people.show', $person->id)->with('status', 'Scheda creata.');
        });
    }

    public function update(Request $request, string $person): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->attempt(function () use ($person, $data): RedirectResponse {
            $this->people->update($person, $data);

            return back()->with('status', 'Scheda salvata.');
        });
    }

    public function renew(Request $request, string $person): RedirectResponse
    {
        $data = Input::of($request->validate([
            'account_id' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'max:20'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
        ]));
        $amount = Money::parse(Input::string($data, 'amount'));
        if ($amount === null || $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Importo non valido.']);
        }
        $method = Input::optionalString($data, 'method');

        return $this->attempt(function () use ($person, $data, $amount, $method): RedirectResponse {
            $r = $this->memberships->renewWithPayment($person, Input::string($data, 'account_id'), $amount, Input::string($data, 'date'), null, $method === null ? null : PaymentMethod::from($method));

            return back()->with('status', 'Tessera '.$r['social_year'].' registrata'.($r['receipt'] !== null ? ", ricevuta n. {$r['receipt']}." : '.'));
        });
    }

    public function grant(Request $request, string $person): RedirectResponse
    {
        $data = Input::of($request->validate([
            'social_year' => ['required', 'regex:/^\d{4}(\/\d{4})?$/'],
            'reason' => ['required', 'string', 'max:200'],
        ]));

        return $this->attempt(function () use ($person, $data): RedirectResponse {
            $this->memberships->grantManually($person, Input::string($data, 'social_year'), Input::string($data, 'reason'));

            return back()->with('status', 'Tessera registrata senza incasso.');
        });
    }

    public function revoke(string $membership): RedirectResponse
    {
        return $this->attempt(function () use ($membership): RedirectResponse {
            $this->memberships->revoke($membership);

            return back()->with('status', 'Tessera tolta.');
        });
    }

    /** Consenso dato o revocato in segreteria (modulo cartaceo, a voce): per un minore lo dà il genitore o tutore. */
    public function consent(Request $request, string $person): RedirectResponse
    {
        $data = Input::of($request->validate([
            'channel' => ['required', Rule::enum(ConsentChannel::class)],
            'granted' => ['required', 'boolean'],
            'source' => ['required', Rule::in([ConsentSource::Paper->value, ConsentSource::Oral->value, ConsentSource::Admin->value])],
            'given_by' => ['nullable', 'uuid'],
        ]));
        $p = Person::query()->findOrFail($person);
        $givenBy = Input::optionalString($data, 'given_by');
        if ($givenBy !== null && ! in_array($givenBy, array_column($this->guardians->of($p->id), 'id'), true)) {
            throw ValidationException::withMessages(['ledger' => 'Il consenso per un minore lo dà uno dei suoi tutori.']);
        }
        $channel = ConsentChannel::from(Input::string($data, 'channel'));
        $granted = $request->boolean('granted');
        $this->consents->set($p->id, $channel, $granted, ConsentSource::from(Input::string($data, 'source')), $givenBy);

        return back()->with('status', $channel->label().': '.($granted ? 'consenso registrato.' : 'consenso revocato.'));
    }

    /** «Elimina»: la persona diventa anonima (PersonDeletion). Spento con SAAS_PERSON_DELETE (404). */
    public function destroy(string $person): RedirectResponse
    {
        if (! $this->deletion->enabled()) {
            abort(404);
        }

        return $this->attempt(fn (): RedirectResponse => redirect()->route('people')->with('status', $this->deletion->delete($person)));
    }

    public function leave(Request $request, string $person): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'reason' => ['nullable', 'string', 'max:190'],
        ]));

        return $this->attempt(function () use ($person, $data): RedirectResponse {
            $this->people->leave($person, Input::string($data, 'date'), Input::optionalString($data, 'reason') ?? '');

            return back()->with('status', 'Uscita registrata.');
        });
    }

    /** «Sospendi»: il socio non si prenota, non si iscrive e non gli si incassa la quota finché non lo si riattiva. */
    public function suspend(string $person): RedirectResponse
    {
        $suspensions = app(SuspensionService::class);
        abort_unless($suspensions->enabled(), 404);

        return $this->attempt(function () use ($suspensions, $person): RedirectResponse {
            $suspensions->suspend($person);

            return back()->with('status', 'Socio sospeso: è inattivo finché non lo riattivi.');
        });
    }

    public function reactivate(string $person): RedirectResponse
    {
        $suspensions = app(SuspensionService::class);
        abort_unless($suspensions->enabled(), 404);

        return $this->attempt(function () use ($suspensions, $person): RedirectResponse {
            $suspensions->reactivate($person);

            return back()->with('status', 'Socio riattivato.');
        });
    }

    /** Ricerca rapida per la prima nota e i collegamenti (ospitante, tutore): solo nome e tessera. */
    public function lookup(Request $request): JsonResponse
    {
        $q = $request->string('q')->toString();
        if (mb_strlen(trim($q)) < 2) {
            return new JsonResponse([]);
        }

        return new JsonResponse($this->people->search($q)->whereNull('left_on')->orderBy('last_name')->limit(10)
            ->get(['id', 'first_name', 'last_name', 'card_number', 'type'])
            ->map(static fn (Person $p): array => [
                'id' => $p->id,
                'label' => $p->last_name.' '.$p->first_name.($p->card_number !== null ? ' · tessera '.$p->card_number : ''),
                'type' => $p->type->value,
            ])->values());
    }

    /** Il primo numero di tessera libero, chiesto dalla scheda di una persona già registrata. */
    public function firstFreeCard(): JsonResponse
    {
        return new JsonResponse(['card' => $this->people->firstFreeCard()]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'start_month' => ['required', 'integer', 'between:1,12'],
            'fee' => ['nullable', 'string', 'max:20'],
            'family_discount_pct' => ['nullable', 'integer', 'between:0,100'],
            'warn_days' => ['nullable', 'integer', 'between:1,365'],
            'keep_months' => ['nullable', 'integer', 'between:1,120'],
        ]));
        $fee = Input::optionalString($data, 'fee');
        $cents = $fee === null ? 0 : Money::parse($fee);
        if ($cents === null || $cents < 0) {
            throw ValidationException::withMessages(['fee' => 'Importo non valido.']);
        }
        $this->settings->set(MembershipService::START_MONTH, (int) $request->integer('start_month'));
        $this->settings->set(MembershipService::DEFAULT_FEE, $cents);
        $this->settings->set(MembershipService::FAMILY_DISCOUNT, $request->integer('family_discount_pct', 0));
        $this->settings->set(CertificateService::WARN_DAYS, $request->integer('warn_days', 30));
        // «Certificati scaduti»: mesi dopo la scadenza in cui si cancellano (solo con la conservazione accesa).
        if ($this->deletion->enabled() && $request->filled('keep_months')) {
            $this->settings->set(CertificateService::KEEP_MONTHS, $request->integer('keep_months', CertificateService::DEFAULT_KEEP_MONTHS));
        }

        return back()->with('status', 'Impostazioni della quota associativa salvate.');
    }

    private function form(?Person $person, Request $request): Response
    {
        $year = $this->memberships->membershipYear();
        // Codice fiscale, IBAN e note si aprono solo con il permesso di esportare l'anagrafica, e la lettura va nel registro.
        $sensitive = $request->user()?->can('people.export') === true;
        if ($person !== null && $sensitive) {
            $this->audit->record('person.sensitive_read', 'app.people', $person->id, ['fields' => ['tax_code', 'iban', 'notes']]);
        }

        return Inertia::render('Soci/Scheda', [
            'person' => $person === null ? null : [
                'sensitive' => $sensitive,
                'id' => $person->id,
                'type' => $person->type->value,
                'is_entity' => $person->is_entity,
                'entity_same_section' => $person->entity_same_section,
                'first_name' => $person->first_name,
                'last_name' => $person->last_name,
                'email' => $person->email,
                'phone' => $person->phone,
                'card_number' => $person->card_number,
                'tax_code' => $sensitive ? $person->tax_code : null,
                'birth_date' => $person->birth_date?->format('Y-m-d'),
                'birth_place' => $person->birth_place,
                'address' => is_array($person->address) && is_string($person->address['text'] ?? null) ? $person->address['text'] : '',
                'iban' => $sensitive ? $person->iban : null,
                'notes' => $sensitive ? $person->notes : null,
                'level_id' => $person->level_id,
                'family_head_id' => $person->family_head_id,
                'family_head_name' => $person->family_head_id === null ? null : Person::query()->find($person->family_head_id)?->fullName(),
                'family' => Person::query()->where('family_head_id', $person->id)->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'is_entity'])->map(static fn (Person $f): array => ['id' => $f->id, 'name' => $f->fullName()])->values()->all(),
                'joined_on' => $person->joined_on?->format('Y-m-d'),
                'left_on' => $person->left_on?->format('d/m/Y'),
                'left_reason' => $person->left_reason,
                'suspended_on' => app(SuspensionService::class)->enabled() ? $person->suspended_at?->setTimezone('Europe/Rome')->format('d/m/Y') : null,
                'can_suspend' => app(SuspensionService::class)->enabled() && $person->type->isMember() && ! $person->type->isAutoRenewed(),
                'minor' => Age::isMinor($person->birth_date?->format('Y-m-d'), now()->toDateString()),
                'active' => $this->memberships->isActive($person->id),
                'memberships' => $this->memberships->history($person->id),
                'fee' => Money::plain($this->memberships->feeFor($person)),
                'guardians' => $this->guardians->of($person->id),
                'dependents' => $this->guardians->dependentsOf($person->id),
                'consents' => $this->consents->current($person->id),
                // I dati sanitari si aprono (e si annotano nel registro) solo per chi li può vedere.
                'certificates' => $request->user()?->can('health.view') === true ? $this->certificates->forPerson($person->id) : null,
                // Storico (come la scheda del plugin): corsi con i mesi, date prenotate; le ricevute solo a chi vede la contabilità.
                'history' => $this->history->history($person->id),
                'receipts' => $request->user()?->can('accounting.view') === true ? array_slice($this->receipts->forPeople([$person->id]), 0, 30) : null,
                // Attestazione annuale dei versamenti in PDF (dal plugin): gli anni con almeno un versamento.
                'statement_years' => $request->user()?->can('accounting.view') === true ? $this->statements->years($person->id) : [],
                // Ultimi movimenti a nome della persona (dal plugin, rows_of_person), con il collegamento alla prima nota filtrata.
                'movements' => $request->user()?->can('accounting.view') === true ? $this->ledger->personRows($person->id, 15) : null,
            ],
            // Per una scheda nuova subito; per una esistente solo quando si preme «Primo libero» ({@see self::firstFreeCard()}).
            'firstFreeCard' => $person === null ? $this->people->firstFreeCard() : null,
            'types' => self::types(),
            // Solo livelli attivi, più quello già assegnato a questo socio se nel frattempo è stato disattivato.
            'levels' => MemberLevel::query()->where(static fn (Builder $q) => $q->where('active', true)->orWhere('id', $person?->level_id))->orderBy('sort_order')->get(['id', 'name', 'active'])
                ->map(static fn (MemberLevel $l): array => ['id' => $l->id, 'name' => $l->active ? $l->name : $l->name.' (non attivo)'])->values(),
            'accounts' => $this->ledger->openAccounts(),
            'socialYear' => ['current' => $year->label(), 'next' => $year->next()->label()],
            'renewal' => $person === null ? null : $this->memberships->renewalPlan($person->id),
            'settings' => [
                'start_month' => $this->memberships->activityStartMonth(),
                'fee' => Money::plain($this->settings->int(MembershipService::DEFAULT_FEE, 0)),
                'family_discount_pct' => $this->memberships->familyDiscount(),
                'warn_days' => $this->certificates->warnDays(),
                'keep_months' => $this->deletion->enabled() ? $this->certificates->keepMonths() : null,
            ],
            'consentChannels' => array_map(static fn (ConsentChannel $c): array => ['value' => $c->value, 'label' => $c->label()], ConsentChannel::cases()),
            'consentSources' => array_map(static fn (ConsentSource $c): array => ['value' => $c->value, 'label' => $c->label()], [ConsentSource::Paper, ConsentSource::Oral, ConsentSource::Admin]),
            'certificateKinds' => array_map(static fn (CertificateKind $k): array => ['value' => $k->value, 'label' => $k->label()], CertificateKind::cases()),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'canSettings' => $request->user()?->can('org.settings') ?? false,
            'canDelete' => $person !== null && $this->deletion->enabled() && ($request->user()?->can('people.edit') ?? false),
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = Input::of($request->validate([
            'type' => ['required', Rule::enum(MemberType::class)],
            'is_entity' => ['nullable', 'boolean'],
            'entity_same_section' => ['nullable', 'boolean'],
            'first_name' => ['required_unless:is_entity,1,true', 'nullable', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'string', 'max:190'],
            'phone' => ['nullable', 'string', 'max:60'],
            'card_number' => ['nullable', 'string', 'max:40'],
            'tax_code' => ['nullable', 'string', 'max:32'],
            'birth_date' => ['nullable', 'string', 'max:10'],
            'birth_place' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:190'],
            'iban' => ['nullable', 'string', 'max:42'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'level_id' => ['nullable', 'uuid'],
            'family_head_id' => ['nullable', 'uuid'],
            'host_person_id' => ['nullable', 'uuid'],
            'joined_on' => ['nullable', 'string', 'max:10'],
        ]));
        $address = Input::optionalString($data, 'address');
        $data['address'] = $address === null ? null : ['text' => $address];

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @return list<array{value: string, label: string}> */
    private static function types(): array
    {
        return array_map(static fn (MemberType $t): array => ['value' => $t->value, 'label' => $t->label()], MemberType::cases());
    }

    /** @param  Closure(): RedirectResponse  $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (PeopleError $e) {
            throw ValidationException::withMessages(['ledger' => implode(' ', $e->messages)]);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
    }
}
