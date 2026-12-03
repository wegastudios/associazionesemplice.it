<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Cifratura\Contracts\HasEncryptedFields;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Certificati e chiavi per la tessera nel telefono. Le chiavi private sono cifrate e non tornano mai al browser.
 *
 * @property string $id
 * @property string|null $apple_pass_type
 * @property string|null $apple_team
 * @property string|null $apple_cert_pem
 * @property string|null $apple_wwdr_pem
 * @property string|null $apple_expires
 * @property string|null $apple_key
 * @property string|null $google_issuer
 * @property string|null $google_email
 * @property string|null $google_key
 */
final class WalletSettings extends OrgModel
{
    use HasEncryptedFields;

    protected $table = 'app.wallet_settings';

    /** @var list<string> */
    protected $fillable = ['apple_pass_type', 'apple_team', 'apple_cert_pem', 'apple_wwdr_pem', 'apple_expires', 'apple_key', 'google_issuer', 'google_email', 'google_key'];

    /** @var list<string> */
    protected $hidden = ['apple_key_enc', 'google_key_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['apple_key' => Encrypted::class.':bound', 'google_key' => Encrypted::class.':bound'];
    }
}
