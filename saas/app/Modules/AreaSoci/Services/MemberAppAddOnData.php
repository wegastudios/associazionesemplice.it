<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\AreaSoci\Models\PushKeys;
use App\Modules\AreaSoci\Models\PushSubscription;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/**
 * I dati dell'add-on «App dei soci»: dispositivi delle notifiche e chiavi VAPID dell'associazione. Non seguono i 12 mesi:
 * senza l'add-on le notifiche non servono e non devono restare da noi, quindi si cancellano subito (revokeNow) dal passaggio
 * notturno; la cancellazione a 12 mesi le trova già vuote. I nomi e le impostazioni dell'app restano (non sono dati personali).
 */
final readonly class MemberAppAddOnData implements AddOnData
{
    public function __construct(private AuditLog $audit) {}

    public function feature(): Feature
    {
        return Feature::MemberApp;
    }

    public function count(): int
    {
        return PushSubscription::query()->count() + PushKeys::query()->count();
    }

    public function purge(): int
    {
        return $this->revokeNow();
    }

    /** Cancella subito dispositivi e chiavi. Restituisce quante righe ha tolto. */
    public function revokeNow(): int
    {
        $n = PushSubscription::query()->count() + PushKeys::query()->count();
        if ($n === 0) {
            return 0;
        }
        PushSubscription::query()->delete();
        PushKeys::query()->delete();
        $this->audit->record('push.revoked_no_addon', 'app.push_keys', null, ['rows' => $n]);

        return $n;
    }
}
