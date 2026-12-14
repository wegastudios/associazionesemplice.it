<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Http\Controllers;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Contracts\ReminderSms;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Rules\SmsRules;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Comunicazioni\Services\ReminderSmsService;
use App\Modules\Comunicazioni\Services\SmsService;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** SMS ai soci: impostazioni del fornitore, invio a un gruppo, storico e consumo del mese. */
final readonly class SmsController
{
    public function __construct(private SmsService $service, private Activities $activities, private OrgContacts $contacts, private OrgSettings $orgSettings) {}

    public function index(Request $request): Response
    {
        $providers = [];
        foreach (SmsService::providers() as $id => $label) {
            $providers[] = ['id' => $id, 'label' => $label, 'fields' => SmsService::fieldsOf($id)];
        }

        return Inertia::render('Comunicazioni/Sms', [
            'settings' => $this->service->settingsView(),
            'reminders' => $this->orgSettings->get(ReminderSms::SETTING) === true,
            'providers' => $providers,
            'broadcasts' => Broadcast::query()->where('channel', 'sms')->orderByDesc('created_at')->limit(30)->get()->map(fn (Broadcast $b): array => [
                'id' => $b->id, 'audience' => $b->audience === ReminderSmsService::AUDIENCE ? ReminderSmsService::LABEL : (BroadcastService::audienceLabels()[$b->audience] ?? $b->audience), 'status' => $b->status,
                'total' => $b->total, 'sent' => $b->sent, 'failed' => $b->failed, 'parts' => $b->parts, 'created_at' => $b->created_at->toIso8601String(),
            ])->values()->all(),
            'audiences' => BroadcastService::audienceLabels(),
            'activities' => $this->activities->options(),
            'partsThisMonth' => $this->service->partsThisMonth(),
            'usage' => $this->service->usage(),
            'contactsOk' => $this->contacts->complete(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'provider' => ['required', 'string', 'max:20'],
            'sender' => ['required', 'string', 'max:40'],
            'keys' => ['nullable', 'array'],
            'keys.*' => ['nullable', 'string', 'max:300'],
        ]));
        $keys = [];
        $raw = $request->input('keys');
        foreach (is_array($raw) ? $raw : [] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $keys[$k] = $v;
            }
        }
        try {
            $this->service->saveSettings(Input::string($data, 'provider'), Input::string($data, 'sender'), $keys);
        } catch (BroadcastError $e) {
            return back()->withErrors(['sms' => $e->getMessage()]);
        }

        return back()->with('status', 'Impostazioni degli SMS salvate.');
    }

    /** Anche i promemoria della tessera per SMS, a chi ha dato il consenso: ogni SMS costa. */
    public function reminders(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['reminders' => ['required', 'boolean']]));
        $this->orgSettings->set(ReminderSms::SETTING, Input::bool($data, 'reminders', false));

        return back()->with('status', 'Scelta sui promemoria per SMS salvata.');
    }

    /** Toglie fornitore e chiavi degli SMS: da noi non resta nulla (lo storico degli invii sì). */
    public function clear(): RedirectResponse
    {
        $this->service->clearSettings();

        return back()->with('status', 'Chiavi degli SMS tolte: da noi non ne resta nessuna.');
    }

    public function check(): RedirectResponse
    {
        $r = $this->service->check();

        return back()->with('status', $r['ok'] ? 'Collegamento riuscito.'.($r['credits'] !== null ? " Crediti: {$r['credits']}." : '') : 'Collegamento non riuscito: '.$r['message']);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'body' => ['required', 'string', 'max:'.SmsRules::MAX_CHARS],
            'audience' => ['required', 'string', 'max:40'],
            'ref' => ['nullable', 'uuid'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]));
        try {
            $userId = $request->user()?->getAuthIdentifier();
            $id = $this->service->create(
                Input::string($data, 'body'),
                Input::string($data, 'audience'),
                Input::optionalString($data, 'ref'),
                Input::optionalString($data, 'date'),
                is_string($userId) ? $userId : null,
            );
        } catch (BroadcastError $e) {
            return back()->withErrors(['sms' => $e->getMessage()])->withInput();
        }

        return to_route('comunicazioni.show', $id)->with('status', 'SMS in invio.');
    }
}
