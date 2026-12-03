<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\AreaSoci\Models\PushKeys;
use App\Modules\AreaSoci\Models\PushSubscription;
use App\Modules\AreaSoci\Models\WalletSettings;
use App\Modules\AreaSoci\Wallet\MemberWallet;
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
    public function __construct(private AuditLog $audit, private MemberWallet $wallet) {}

    public function feature(): Feature
    {
        return Feature::MemberApp;
    }

    public function count(): int
    {
        return PushSubscription::query()->count() + PushKeys::query()->count() + WalletSettings::query()->count();
    }

    public function purge(): int
    {
        return $this->revokeNow();
    }

    /**
     * Cancella subito dispositivi, chiavi delle notifiche, certificati e chiavi del Wallet. Restituisce quante righe ha tolto.
     * Le tessere già aggiunte ai telefoni non si possono revocare da qui: non teniamo l'elenco di quelle emesse né un servizio
     * di aggiornamento verso Apple o Google; il codice QR resta quello firmato, che si verifica ogni volta.
     */
    public function revokeNow(): int
    {
        $push = PushSubscription::query()->count() + PushKeys::query()->count();
        $wallet = WalletSettings::query()->count();
        if ($push > 0) {
            PushSubscription::query()->delete();
            PushKeys::query()->delete();
            $this->audit->record('push.revoked_no_addon', 'app.push_keys', null, ['rows' => $push]);
        }
        if ($wallet > 0) {
            $this->wallet->clear();
        }

        return $push + $wallet;
    }
}
