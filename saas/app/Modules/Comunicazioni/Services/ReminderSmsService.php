<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\Comunicazioni\Contracts\ReminderSms;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Models\CommunicationSettings;
use App\Modules\Comunicazioni\Rules\SmsRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\Audiences;
use App\Modules\Soci\Contracts\ConsentChannel;
use Illuminate\Database\DatabaseManager;

/** Vedi ReminderSms. Gli SMS dei promemoria contano nel tetto del mese, raccolti in una riga al giorno dello storico. */
final readonly class ReminderSmsService implements ReminderSms
{
    public const AUDIENCE = 'reminder';

    public const LABEL = 'Promemoria della tessera';

    public function __construct(
        private AddOns $addOns,
        private OrgContext $context,
        private OrgSettings $settings,
        private Audiences $audiences,
        private SmsService $sms,
        private DatabaseManager $db,
    ) {}

    public function send(string $personId, string $text): bool
    {
        $orgId = $this->context->require()->id;
        if (! $this->addOns->enabled(Feature::Communications, $orgId) || $this->settings->get(self::SETTING) !== true) {
            return false;
        }
        $gateway = $this->sms->gateway();
        $person = $this->audiences->people([$personId])[0] ?? null;
        if ($gateway === null || $person === null || $person['anonymized'] || $this->audiences->withConsent(ConsentChannel::Sms, [$personId]) === []) {
            return false;
        }
        $phone = $person['phone'] === null ? '' : SmsRules::e164($person['phone']);
        $name = $this->db->connection($this->context->require()->connection)->table('app.orgs')->value('name');
        $message = SmsRules::personalize($text, $person['first_name'], is_string($name) ? $name : '');
        $usage = $this->sms->usage();
        if ($phone === '' || $usage['used'] + $usage['queued'] + SmsRules::measure($message)['parts'] > $usage['cap']) {
            return false;
        }
        $sender = CommunicationSettings::query()->value('sms_sender');
        $result = $gateway->send($phone, $message, is_string($sender) ? $sender : '');
        if (! $result['ok']) {
            return false; // il promemoria è già partito per email: nessun nuovo tentativo
        }
        $this->note($orgId, $personId, max(1, $result['parts']));

        return true;
    }

    private function note(string $orgId, string $personId, int $parts): void
    {
        $day = Broadcast::query()->where('channel', 'sms')->where('audience', self::AUDIENCE)->where('created_at', '>=', now()->startOfDay())->first()
            ?? Broadcast::create(['channel' => 'sms', 'subject' => 'SMS', 'body' => self::LABEL, 'audience' => self::AUDIENCE, 'status' => 'done']);
        $db = $this->db->connection($this->context->require()->connection);
        $row = $db->table('app.broadcast_recipients')->where('broadcast_id', $day->id)->where('person_id', $personId);
        if ((clone $row)->exists()) {
            $row->increment('parts', $parts, ['sent_at' => now()]);
        } else {
            $db->table('app.broadcast_recipients')->insert(['org_id' => $orgId, 'broadcast_id' => $day->id, 'person_id' => $personId, 'status' => 'sent', 'sent_at' => now(), 'parts' => $parts]);
        }
        $sent = $db->table('app.broadcast_recipients')->where('broadcast_id', $day->id);
        Broadcast::query()->whereKey($day->id)->update(['total' => (clone $sent)->count(), 'sent' => (clone $sent)->count(), 'parts' => (int) $sent->sum('parts'), 'finished_at' => now()]);
    }
}
