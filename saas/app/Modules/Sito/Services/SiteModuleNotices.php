<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Sito\Mail\SiteModuleNotice;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;

/** Manda a titolare e amministratori dell'associazione l'avviso di un cambio di script. */
final readonly class SiteModuleNotices
{
    public function __construct(private DatabaseManager $db) {}

    public function send(string $orgId, string $action, string $module, ?string $reason = null): void
    {
        $db = $this->db->connection('pgsql');
        $org = $db->table('core.orgs')->where('id', $orgId)->value('name');
        $emails = $db->table('core.org_users as m')->join('core.users as u', 'u.id', '=', 'm.user_id')
            ->where('m.org_id', $orgId)->whereIn('m.role', [OrgRole::Owner->value, OrgRole::Admin->value])->pluck('u.email')->all();
        foreach ($emails as $email) {
            if (is_string($email)) {
                $notice = new SiteModuleNotice($action, $module, is_string($org) ? $org : '', $reason);
                MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $email), $notice, MailQueue::URGENT, now()->addHours(MailQueue::BULK_RETRY_HOURS)));
            }
        }
    }
}
