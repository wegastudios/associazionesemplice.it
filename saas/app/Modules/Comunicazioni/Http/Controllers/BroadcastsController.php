<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Http\Controllers;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Comunicazioni\Services\ReminderSmsService;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContacts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Comunicazioni email a gruppi: scrivere, provare, vedere lo storico e chi non ha ricevuto. */
final readonly class BroadcastsController
{
    public function __construct(private BroadcastService $service, private Activities $activities, private OrgContacts $contacts) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Comunicazioni/Elenco', [
            'broadcasts' => $this->service->recent()->map(fn (Broadcast $b): array => $this->row($b))->values()->all(),
            'audiences' => BroadcastService::emailAudiences(),
            'activities' => $this->activities->options(),
            'contactsOk' => $this->contacts->complete(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'subject' => ['required', 'string', 'max:300'],
            'body' => ['required', 'string', 'max:20000'],
            'audience' => ['required', 'string', 'in:'.implode(',', array_keys(BroadcastService::emailAudiences()))],
            'ref' => ['nullable', 'uuid'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]));
        try {
            $userId = $request->user()?->getAuthIdentifier();
            $id = $this->service->create(
                Input::string($data, 'subject'),
                Input::string($data, 'body'),
                Input::string($data, 'audience'),
                Input::optionalString($data, 'ref'),
                Input::optionalString($data, 'date'),
                is_string($userId) ? $userId : null,
            );
        } catch (BroadcastError $e) {
            return back()->withErrors(['broadcast' => $e->getMessage()])->withInput();
        }

        return to_route('comunicazioni.show', $id)->with('status', 'Comunicazione in invio: le email partono a gruppi, nel rispetto del limite orario della posta.');
    }

    /** Una prova al solo indirizzo dell'operatore. */
    public function test(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['subject' => ['required', 'string', 'max:300'], 'body' => ['required', 'string', 'max:20000']]));
        $user = $request->user();
        $email = data_get($user, 'email');
        $to = is_string($email) ? $email : '';
        $name = data_get($user, 'name');
        try {
            $this->service->sendTest(Input::string($data, 'subject'), Input::string($data, 'body'), $to, is_string($name) ? (string) strtok($name, ' ') : '');
        } catch (BroadcastError $e) {
            return back()->withErrors(['broadcast' => $e->getMessage()])->withInput();
        }

        return back()->with('status', "Prova inviata a {$to}.")->withInput();
    }

    public function show(string $broadcast): Response
    {
        $b = Broadcast::query()->findOrFail($broadcast);

        return Inertia::render('Comunicazioni/Dettaglio', [
            'broadcast' => $this->row($b) + ['body' => $b->body],
            'recipients' => $this->service->recipientsOf($b->id),
            'canEdit' => request()->user()?->can('people.edit') ?? false,
        ]);
    }

    public function retry(string $broadcast): RedirectResponse
    {
        try {
            $n = $this->service->retryFailed(Broadcast::query()->where('channel', 'email')->findOrFail($broadcast)->id);
        } catch (BroadcastError $e) {
            return back()->withErrors(['broadcast' => $e->getMessage()]);
        }

        return back()->with('status', $n === 0 ? 'Nessuna email da rimandare.' : ($n === 1 ? 'Rimessa in coda 1 email.' : "Rimesse in coda {$n} email."));
    }

    /** @return array{id: string, channel: string, subject: string, audience: string, status: string, total: int, sent: int, failed: int, no_email: int, created_at: string, finished_at: string|null} */
    private function row(Broadcast $b): array
    {
        return [
            'id' => $b->id, 'channel' => $b->channel, 'subject' => $b->subject, 'audience' => $b->audience === ReminderSmsService::AUDIENCE ? ReminderSmsService::LABEL : (BroadcastService::audienceLabels()[$b->audience] ?? $b->audience), 'status' => $b->status,
            'total' => $b->total, 'sent' => $b->sent, 'failed' => $b->failed, 'no_email' => $b->no_email,
            'created_at' => $b->created_at->toIso8601String(), 'finished_at' => $b->finished_at?->toIso8601String(),
        ];
    }
}
