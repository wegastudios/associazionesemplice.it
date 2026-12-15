<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Risorse\Contracts\Typology;
use App\Modules\Risorse\Mail\ResourceMail;
use App\Modules\Risorse\Models\Resource;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Email delle risorse (dal Resources del plugin): il promemoria della prenotazione da 2 a 48 ore prima (una volta sola,
 * non a chi ha prenotato dentro quelle ore) e l'avviso «si è liberata» al primo della lista d'attesa di una risorsa
 * stagionale; l'assegnazione resta alla segreteria. Solo con l'interruttore acceso.
 */
final readonly class ResourceMails
{
    public const KIND = 'resource';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
        private ReservationService $reservations,
        private AuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::ResourceMails);
    }

    /** @return int promemoria mandati (con $dry solo contati) */
    public function sendReminders(bool $dry = false): int
    {
        $c = $this->connection();
        $now = ReservationService::now();
        $sent = 0;
        foreach (Resource::query()->whereNull('archived_at')->whereNotNull('remind_hours')->get() as $res) {
            $hours = (int) $res->remind_hours;
            $until = date('Y-m-d H:i:s', (int) strtotime($now.' +'.$hours.' hours'));
            $rows = $c->table('app.reservations')->where('resource_id', $res->id)->where('kind', 'booking')->where('status', 'booked')
                ->whereNotNull('person_id')->where('starts_at', '>', $now)->where('starts_at', '<=', $until)
                ->whereRaw("created_at <= (starts_at AT TIME ZONE 'Europe/Rome') - make_interval(hours => ?)", [$hours])
                ->orderBy('starts_at')->get(['id', 'person_id', 'starts_at', 'ends_at', 'guests', 'fee_due_cents']);
            $ids = array_values(array_filter($rows->pluck('id')->all(), 'is_string'));
            $paid = $this->reservations->settled($ids);
            foreach ($rows as $r) {
                $id = is_string($r->id ?? null) ? $r->id : '';
                $personId = is_string($r->person_id ?? null) ? $r->person_id : '';
                $to = $this->person($personId);
                if ($id === '' || $to === null || $c->table('app.reminders')->where('person_id', $personId)->where('kind', self::KIND)->where('ref', $id)->exists()) {
                    continue;
                }
                $sent++;
                if ($dry) {
                    continue;
                }
                $c->table('app.reminders')->insertOrIgnore(['org_id' => $this->context->require()->id, 'person_id' => $personId, 'kind' => self::KIND, 'ref' => $id]);
                $start = (int) strtotime(is_string($r->starts_at ?? null) ? $r->starts_at : '');
                $end = is_string($r->ends_at ?? null) ? substr($r->ends_at, 11, 5) : '';
                $guests = json_decode(is_string($r->guests ?? null) ? $r->guests : '[]', true);
                $guests = is_array($guests) ? array_values(array_filter($guests, 'is_string')) : [];
                $left = max(0, (int) (is_numeric($r->fee_due_cents ?? null) ? $r->fee_due_cents : 0) - ($paid[$id] ?? 0));
                $lines = [OrgTexts::say('ti ricordiamo la prenotazione di «{risorsa}» il {quando}.', ['risorsa' => $res->name, 'quando' => date('d/m/Y', $start).' dalle '.date('H:i', $start).($end !== '' ? ' alle '.$end : '')])];
                if ($guests !== []) {
                    $lines[] = 'Ospiti: '.implode(', ', $guests).'.';
                }
                if ($left > 0) {
                    $lines[] = 'Da pagare: '.Money::format($left).'.';
                }
                $lines[] = OrgTexts::say('Se non puoi venire, annullala dall\'area soci o scrivi alla segreteria: così la fascia torna libera per altri soci.');
                $this->send($to, 'Promemoria: '.$res->name.', '.date('d/m H:i', $start), $lines);
            }
        }

        return $sent;
    }

    /** Avvisa il primo della lista d'attesa che la risorsa stagionale si è liberata (come notify_waitlist del plugin). */
    public function notifyWaitlist(string $resourceId): void
    {
        $res = Resource::query()->find($resourceId);
        if (! $this->enabled() || $res === null || $res->typology !== Typology::Seasonal) {
            return;
        }
        $first = $this->reservations->waitlist($res->id)[0] ?? null;
        $to = $first === null ? null : $this->person($first['person_id']);
        if ($first === null || $to === null) {
            return;
        }
        $this->send($to, OrgTexts::say('Si è liberata: {risorsa}', ['risorsa' => $res->name]), [
            OrgTexts::say('«{risorsa}» si è liberata e tu sei in cima alla lista d\'attesa.', ['risorsa' => $res->name]), OrgTexts::say('La segreteria ti contatterà per l\'assegnazione.'),
        ]);
        $this->audit->record('resource.waitlist_notified', 'app.resources', $res->id, ['person_id' => $first['person_id']]);
    }

    /**
     * @param  array{first_name: string, email: string}  $to
     * @param  list<string>  $lines
     */
    private function send(array $to, string $subject, array $lines): void
    {
        try {
            $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('name');
            Notification::route('mail', $to['email'])->notify(new ResourceMail($subject, 'Ciao '.$to['first_name'].',', $lines, is_string($org) ? $org : ''));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{first_name: string, email: string}|null solo con un indirizzo valido */
    private function person(string $id): ?array
    {
        $p = $this->connection()->table('app.people')->where('id', $id)->whereNull('anonymized_at')->whereNull('deleted_at')->first(['first_name', 'email']);
        if ($p === null) {
            return null;
        }
        $email = is_string($p->email ?? null) ? $p->email : '';
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return ['first_name' => is_string($p->first_name ?? null) ? $p->first_name : '', 'email' => $email];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
