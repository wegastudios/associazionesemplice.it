<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Fornitori di SMS e di newsletter scelti dall'associazione. Le chiavi sono cifrate con la chiave dell'associazione e
 * non tornano mai al browser: le pagine dicono solo se sono impostate.
 *
 * @property string $id
 * @property string|null $sms_provider
 * @property string|null $sms_sender
 * @property array<string, string>|null $sms_config
 * @property string|null $newsletter_provider
 * @property string|null $newsletter_list
 * @property array<string, string>|null $newsletter_config
 */
final class CommunicationSettings extends OrgModel
{
    use Audited;

    protected $table = 'app.communication_settings';

    /** @var list<string> */
    protected $fillable = ['sms_provider', 'sms_sender', 'sms_config', 'newsletter_provider', 'newsletter_list', 'newsletter_config'];

    /** @var list<string> */
    protected $hidden = ['sms_config_enc', 'newsletter_config_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sms_config' => Encrypted::class.':json,bound', 'newsletter_config' => Encrypted::class.':json,bound'];
    }
}
