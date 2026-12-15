<?php

declare(strict_types=1);

namespace App\Modules\Soci\Http\Controllers;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\ApplicationPayments;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\ReminderKinds;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Services\ApplicationService;
use App\Modules\Soci\Services\PeopleService;
use App\Modules\Soci\Services\RegulationService;
use App\Modules\Soci\Services\ReminderService;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Domande di adesione in gestionale, e le impostazioni di domande online e promemoria. */
final readonly class ApplicationsController
{
    public function __construct(
        private ApplicationService $applications,
        private PeopleService $people,
        private OrgSettings $settings,
        private OrgContext $context,
        private DatabaseManager $db,
        private OrgDirectory $directory,
    ) {}

    public function index(Request $request): Response
    {
        $slug = $this->directory->slug($this->context->require()->id);
        $kinds = ReminderKinds::available(app(Features::class), app(AddOns::class));

        return Inertia::render('Soci/Domande', [
            'pending' => $this->applications->pending(),
            'decided' => $this->applications->decided(),
            'firstFreeCard' => $this->people->firstFreeCard(),
            'formUrl' => is_string($slug) ? url('/adesione/'.$slug) : null,
            // Informativa generata dai dati dell'ente (dal plugin): solo il collegamento, con l'interruttore acceso.
            'privacyNotice' => app(Features::class)->enabled(Feature::PrivacyNotice),
            'settings' => [
                'applications_enabled' => $this->applications->enabled(),
                'applications_rules' => $this->applications->needsRules(),
                'applications_pay' => $this->applications->payOnline(),
                'privacy_url' => $this->text(PublicApplicationController::PRIVACY_URL),
                'rules_url' => $this->text(PublicApplicationController::RULES_URL),
                'rules_text' => $this->text(RegulationService::TEXT),
                'rules_version' => $this->text(RegulationService::VERSION),
                'rules_block' => $this->settings->get(RegulationService::BLOCK) === true,
                'reminders_enabled' => $this->settings->get(ReminderService::ENABLED, false) === true,
                'reminders_days' => $this->settings->int(ReminderService::DAYS, 30),
                'reminder_kinds' => array_values(array_filter($kinds, fn (string $k): bool => ReminderKinds::on($this->settings, $k))),
            ],
            'reminderKinds' => array_map(static fn (string $k): array => ['key' => $k, 'label' => ReminderKinds::LABELS[$k]], $kinds),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'canSettings' => $request->user()?->can('org.settings') ?? false,
            'payReady' => app(ApplicationPayments::class)->ready(),
        ]);
    }

    /** I dati del modulo: si aprono (cifrati) solo quando la segreteria guarda la domanda. */
    public function show(Request $request, string $application): Response
    {
        try {
            $a = $this->applications->details($application);
        } catch (PeopleError) {
            abort(404);
        }
        $data = $a->data;

        return Inertia::render('Soci/Domanda', [
            'application' => [
                'id' => $a->id,
                'status' => $a->status,
                'minor' => $a->minor,
                'submitted' => $a->submitted_at->format('d/m/Y H:i'),
                'reason' => $a->reason,
                'person_id' => $a->person_id,
                'type' => MemberType::tryFrom(is_string($data['type'] ?? null) ? $data['type'] : '')?->label() ?? '',
                'data' => $data,
            ],
            'firstFreeCard' => $this->people->firstFreeCard(),
            'paid' => $this->paidFee($a->id),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function approve(Request $request, string $application): RedirectResponse
    {
        $data = Input::of($request->validate(['card_number' => ['nullable', 'string', 'max:40']]));
        $name = $this->db->connection($this->context->require()->connection)->table('app.orgs')->value('name');

        try {
            $personId = $this->applications->approve($application, Input::optionalString($data, 'card_number'), is_string($name) ? $name : '');
        } catch (PeopleError $e) {
            throw ValidationException::withMessages(['ledger' => implode(' ', $e->messages)]);
        }

        return redirect()->route('people.show', $personId)->with('status', 'Domanda approvata: scheda creata.');
    }

    public function reject(Request $request, string $application): RedirectResponse
    {
        $data = Input::of($request->validate(['reason' => ['required', 'string', 'max:200']]));
        try {
            $name = $this->db->connection($this->context->require()->connection)->table('app.orgs')->value('name');
            $this->applications->reject($application, Input::string($data, 'reason'), is_string($name) ? $name : '');
        } catch (PeopleError $e) {
            throw ValidationException::withMessages(['ledger' => implode(' ', $e->messages)]);
        }

        return redirect()->route('applications')->with('status', 'Domanda rifiutata.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'applications_enabled' => ['required', 'boolean'],
            'applications_rules' => ['required', 'boolean'],
            'applications_pay' => ['boolean'],
            'privacy_url' => ['nullable', 'url:https', 'max:300'],
            'rules_url' => ['nullable', 'url:https', 'max:300'],
            'rules_text' => ['nullable', 'string', 'max:20000'],
            'rules_version' => ['nullable', 'string', 'max:20'],
            'rules_block' => ['boolean'],
            'reminders_enabled' => ['required', 'boolean'],
            'reminders_days' => ['required', 'integer', 'between:1,365'],
            'reminder_kinds' => ['array'],
            'reminder_kinds.*' => ['string', Rule::in(array_keys(ReminderKinds::LABELS))],
        ]));
        $this->settings->set(ApplicationService::ENABLED, $request->boolean('applications_enabled'));
        $this->settings->set(ApplicationService::NEEDS_RULES, $request->boolean('applications_rules'));
        $this->settings->set(ApplicationService::PAY_ONLINE, $request->boolean('applications_pay'));
        $this->settings->set(PublicApplicationController::PRIVACY_URL, Input::optionalString($data, 'privacy_url'));
        $this->settings->set(PublicApplicationController::RULES_URL, Input::optionalString($data, 'rules_url'));
        if ($request->has('rules_version')) {
            $version = trim(Input::optionalString($data, 'rules_version') ?? '');
            // Versione cambiata: da adesso tutti devono accettare di nuovo.
            if ($version !== $this->text(RegulationService::VERSION)) {
                $this->settings->set(RegulationService::SINCE, now()->toIso8601String());
                $this->settings->set(RegulationService::VERSION, $version);
            }
            $this->settings->set(RegulationService::TEXT, Input::optionalString($data, 'rules_text'));
            $this->settings->set(RegulationService::BLOCK, $request->boolean('rules_block'));
        }
        $this->settings->set(ReminderService::ENABLED, $request->boolean('reminders_enabled'));
        $this->settings->set(ReminderService::DAYS, $request->integer('reminders_days'));
        if ($request->has('reminder_kinds')) { // i tipi con la funzione spenta non si vedono: la loro scelta resta com'era
            $chosen = $request->array('reminder_kinds');
            foreach (ReminderKinds::available(app(Features::class), app(AddOns::class)) as $kind) {
                $this->settings->set(ReminderKinds::key($kind), in_array($kind, $chosen, true));
            }
        }

        return back()->with('status', 'Impostazioni salvate.');
    }

    /** La quota già pagata online con la domanda, per la segreteria che decide. */
    private function paidFee(string $applicationId): ?string
    {
        $paid = app(ApplicationPayments::class)->paid($applicationId);

        return $paid === null ? null : number_format($paid['cents'] / 100, 2, ',', '.').' €';
    }

    private function text(string $key): string
    {
        $value = $this->settings->get($key);

        return is_string($value) ? $value : '';
    }
}
