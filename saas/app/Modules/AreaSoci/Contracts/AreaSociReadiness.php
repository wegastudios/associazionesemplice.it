<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Contracts;

use App\Modules\AreaSoci\Models\PaymentSettings;
use App\Modules\AreaSoci\Wallet\MemberWallet;
use App\Modules\AreaSoci\Wallet\PlatformAppleCertificate;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;

/**
 * Per saas:communications:status: cosa è acceso e cosa manca ad app dei soci, notifiche, Wallet e SumUp. Sola lettura:
 * non decifra chiavi e non chiama Apple, Google o SumUp.
 *
 * @phpstan-type Row array{name: string, on: bool, missing: list<string>, note: string|null}
 */
final class AreaSociReadiness
{
    public function __construct(
        private readonly AddOns $addOns,
        private readonly Features $features,
        private readonly Entitlements $entitlements,
        private readonly PlatformAppleCertificate $apple,
    ) {}

    /** @return list<Row> con $orgId, da chiamare dentro OrgContext di quella associazione */
    public function rows(?string $orgId = null): array
    {
        $app = $orgId === null ? $this->features->globalDefault(Feature::MemberApp) : $this->addOns->enabled(Feature::MemberApp, $orgId);
        $appleMissing = $this->apple->ready() ? [] : [$this->apple->configured() ? 'certificato Apple non valido (vedi saas:wallet:check)' : 'certificato Apple della piattaforma non configurato'];

        $walletOn = $app;
        $walletMissing = $appleMissing;
        $walletNote = 'Google Wallet: chiave di ogni associazione';
        $sumup = $orgId === null ? $this->features->globalDefault(Feature::SumUp) : $this->addOns->enabled(Feature::SumUp, $orgId);
        $sumupOn = $sumup;
        $sumupMissing = [];
        $sumupNote = 'chiavi di ogni associazione';
        if ($orgId !== null) {
            $wallet = app(MemberWallet::class);
            $walletOn = $app && $wallet->setting();
            $google = $wallet->status()['google'] !== null;
            $walletMissing = $appleMissing === [] || $google ? [] : [...$appleMissing, 'chiave di Google non salvata'];
            $walletNote = 'Apple '.($appleMissing === [] ? 'pronto' : 'non pronto').', Google '.($google ? 'pronto' : 'non pronto');

            $p = PaymentSettings::query()->first();
            $hasPackage = $this->entitlements->for($orgId)->has(Package::MemberArea);
            $sumupOn = $sumup && $hasPackage && $p !== null && $p->sumup_enabled;
            $sumupNote = match (true) {
                ! $sumup => 'interruttore spento',
                ! $hasPackage => 'senza il pacchetto area soci',
                default => null,
            };
            if ($sumupOn) {
                $raw = $p->getAttributes();
                if (($raw['sumup_api_key_enc'] ?? null) === null) {
                    $sumupMissing[] = 'chiave SumUp non salvata';
                }
                if ($p->sumup_merchant_code === null) {
                    $sumupMissing[] = 'codice esercente non salvato';
                }
                if ($p->account_id === null) {
                    $sumupMissing[] = 'conto di accredito non scelto';
                }
            }
        }

        return [
            ['name' => 'App dei soci', 'on' => $app, 'missing' => [], 'note' => null],
            ['name' => 'Notifiche push', 'on' => $app, 'missing' => [], 'note' => 'chiavi create dal sistema'],
            ['name' => 'Tessera nel Wallet', 'on' => $walletOn, 'missing' => $walletMissing, 'note' => $walletNote],
            ['name' => 'Pagamenti SumUp', 'on' => $sumupOn, 'missing' => $sumupMissing, 'note' => $sumupNote],
        ];
    }
}
