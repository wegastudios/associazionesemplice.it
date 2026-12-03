<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Cifratura\Contracts\HasEncryptedFields;
use App\Modules\Core\Contracts\OrgModel;

/**
 * I conti di pagamento online dell'associazione. Le chiavi segrete (Stripe, segreto del webhook, PayPal) sono cifrate
 * con la chiave dell'associazione e non tornano mai al browser: le pagine dicono solo se sono impostate.
 *
 * @property string $id
 * @property bool $stripe_enabled
 * @property string|null $stripe_secret
 * @property string|null $stripe_webhook
 * @property bool $paypal_enabled
 * @property string|null $paypal_client_id
 * @property string|null $paypal_secret
 * @property bool $paypal_live
 * @property bool $satispay_enabled
 * @property string|null $satispay_key_id
 * @property string|null $satispay_private_key
 * @property bool $satispay_live
 * @property bool $sumup_enabled
 * @property string|null $sumup_merchant_code
 * @property string|null $sumup_api_key
 * @property string|null $account_id
 */
final class PaymentSettings extends OrgModel
{
    use Audited;
    use HasEncryptedFields;

    protected $table = 'app.payment_settings';

    /** @var list<string> */
    protected $fillable = ['stripe_enabled', 'stripe_secret', 'stripe_webhook', 'paypal_enabled', 'paypal_client_id', 'paypal_secret', 'paypal_live', 'satispay_enabled', 'satispay_key_id', 'satispay_private_key', 'satispay_live', 'sumup_enabled', 'sumup_merchant_code', 'sumup_api_key', 'account_id'];

    /** @var list<string> */
    protected $hidden = ['stripe_secret_enc', 'stripe_webhook_enc', 'paypal_secret_enc', 'satispay_private_key_enc', 'sumup_api_key_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'stripe_enabled' => 'boolean',
            'stripe_secret' => Encrypted::class.':bound',
            'stripe_webhook' => Encrypted::class.':bound',
            'paypal_enabled' => 'boolean',
            'paypal_secret' => Encrypted::class.':bound',
            'paypal_live' => 'boolean',
            'satispay_enabled' => 'boolean',
            'satispay_private_key' => Encrypted::class.':bound',
            'satispay_live' => 'boolean',
            'sumup_enabled' => 'boolean',
            'sumup_api_key' => Encrypted::class.':bound',
        ];
    }

    /** @return list<string> i metodi pronti (attivi e con le chiavi) */
    public function providers(): array
    {
        $out = [];
        if ($this->stripe_enabled && $this->stripe_secret !== null && $this->account_id !== null) {
            $out[] = 'stripe';
        }
        if ($this->paypal_enabled && $this->paypal_client_id !== null && $this->paypal_secret !== null && $this->account_id !== null) {
            $out[] = 'paypal';
        }
        if ($this->satispay_enabled && $this->satispay_key_id !== null && $this->satispay_private_key !== null && $this->account_id !== null) {
            $out[] = 'satispay';
        }
        if ($this->sumup_enabled && $this->sumup_merchant_code !== null && $this->sumup_api_key !== null && $this->account_id !== null) {
            $out[] = 'sumup';
        }

        return $out;
    }
}
