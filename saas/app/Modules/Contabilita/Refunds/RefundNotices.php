<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Refunds;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Soci\Contracts\People;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Le email dei rimborsi al volontario (dal plugin, Refunds::notify e Reminders::notify): una sola volta per tipo e per
 * richiesta (registro app.reminders, come i promemoria delle scadenze), nessuna a una persona anonimizzata, a un minore
 * scrive al genitore o tutore operativo (come ReminderService). Si mandano dopo il passaggio di stato, fuori dalla sua
 * transazione: un errore di posta non annulla l'approvazione o il pagamento.
 */
final readonly class RefundNotices
{
    public const APPROVED = 'refund_approved';

    public const REJECTED = 'refund_rejected';

    public const PAID = 'refund_paid';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private People $people,
        private Entitlements $entitlements,
    ) {}

    /** true se l'email è partita (o è in coda) adesso. */
    public function send(string $kind, string $refundId, string $personId, string $subject, string $body): bool
    {
        try {
            $to = $this->recipient($personId);
            if ($to === null) {
                return false;
            }
            // Prima si prenota l'invio (chiave unica): due passaggi insieme non mandano due email.
            $claimed = $this->connection()->table('app.reminders')->insertOrIgnore([
                'org_id' => $this->context->require()->id, 'person_id' => $personId, 'kind' => $kind, 'ref' => $refundId,
            ]);
            if ($claimed === 0) {
                return false;
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        try {
            ['name' => $org, 'area' => $area] = $this->org();
            MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $to['email']), new RefundMail($subject, 'Ciao '.$to['name'].',', $body, $org, $area),
                MailQueue::BULK, now()->addHours(MailQueue::BULK_RETRY_HOURS))->forFeature(Feature::VolunteerRefunds, $this->context->require()->id));
        } catch (Throwable $e) {
            // Non è partita: si toglie la prenotazione, così un passaggio successivo dello stesso tipo può riprovare.
            $this->connection()->table('app.reminders')->where('person_id', $personId)->where('kind', $kind)->where('ref', $refundId)->delete();
            report($e);

            return false;
        }

        return true;
    }

    /** @return array{email: string, name: string}|null */
    private function recipient(string $personId): ?array
    {
        $anonymized = $this->connection()->table('app.people')->where('id', $personId)->value('anonymized_at');
        $person = $anonymized === null ? $this->people->card($personId) : null;
        if ($person === null) {
            return null;
        }
        $birth = $person['birth_date'];
        $adultFrom = now('Europe/Rome')->subYears(18)->toDateString();
        if ($birth !== null && $birth > $adultFrom) {
            foreach ($this->people->guardians($personId) as $g) {
                if ($g['operative'] && is_string($g['email']) && filter_var($g['email'], FILTER_VALIDATE_EMAIL) !== false) {
                    return ['email' => $g['email'], 'name' => $g['first_name']];
                }
            }

            return null;
        }
        $email = $person['email'];

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? ['email' => $email, 'name' => $person['first_name']] : null;
    }

    /** @return array{name: string, area: string|null} */
    private function org(): array
    {
        $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->first(['id', 'name', 'slug']);
        if ($org === null || ! is_string($org->id ?? null)) {
            return ['name' => '', 'area' => null];
        }
        $slug = is_string($org->slug ?? null) ? $org->slug : '';
        $area = null;
        if ($slug !== '' && $this->entitlements->for($org->id)->has(Package::MemberArea)) {
            $custom = $this->db->connection('pgsql')->table('core.org_domains')->where('org_id', $org->id)->where('state', 'active')->value('domain');
            $app = config('app.url');
            $scheme = is_string($app) ? parse_url($app, PHP_URL_SCHEME) : null;
            $members = config('saas.members_domain');
            $host = is_string($custom) && $custom !== '' ? $custom : $slug.'.'.(is_string($members) ? $members : 'associazionesemplice.it');
            $area = (is_string($scheme) ? $scheme : 'https').'://'.$host.'/area';
        }

        return ['name' => is_string($org->name ?? null) ? $org->name : '', 'area' => $area];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
