<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Models\CommunicationSettings;
use App\Modules\Comunicazioni\Models\NewsletterSync;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/**
 * I dati delle Comunicazioni per quando l'add-on viene tolto: comunicazioni con i loro destinatari, stato della
 * newsletter e impostazioni dei fornitori. Le chiavi dei fornitori (SMS, newsletter) non seguono i 12 mesi: si
 * cancellano subito, appena l'add-on non c'è più (revokeKeys); la cancellazione a 12 mesi le trova già vuote.
 */
final readonly class ComunicazioniAddOnData implements AddOnData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private AuditLog $audit) {}

    public function feature(): Feature
    {
        return Feature::Communications;
    }

    public function count(): int
    {
        return Broadcast::query()->count() + NewsletterSync::query()->count() + CommunicationSettings::query()->count();
    }

    public function purge(): int
    {
        $total = $this->revokeKeys();
        $recipients = $this->db->connection($this->context->require()->connection)->table('app.broadcast_recipients')->delete();
        $total += $recipients;
        $total += NewsletterSync::query()->count();
        NewsletterSync::query()->delete();
        $total += Broadcast::query()->count();
        Broadcast::query()->delete();

        return $total;
    }

    /**
     * Toglie subito fornitori e chiavi (SMS e newsletter): senza l'add-on non servono a nulla e non devono restare da noi.
     * Restituisce quante righe di impostazioni ha svuotato.
     */
    public function revokeKeys(): int
    {
        $n = 0;
        foreach (CommunicationSettings::query()->get() as $s) {
            if ($s->sms_provider === null && $s->sms_config === null && $s->newsletter_provider === null && $s->newsletter_config === null) {
                continue;
            }
            $s->sms_provider = null;
            $s->sms_sender = null;
            $s->sms_config = null;
            $s->newsletter_provider = null;
            $s->newsletter_list = null;
            $s->newsletter_config = null;
            $s->save();
            $this->audit->record('communications.keys_revoked', 'app.communication_settings', $s->id, []); // senza le chiavi
            $n++;
        }

        return $n;
    }
}
