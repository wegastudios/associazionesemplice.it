<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Cifratura\Contracts\HasEncryptedFields;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Un dispositivo di un socio che riceve le notifiche. Indirizzo e chiavi del dispositivo sono cifrati.
 *
 * @property string $id
 * @property string $person_id
 * @property string|null $session_id
 * @property string $endpoint_hash
 * @property array{endpoint: string, p256dh: string, auth: string} $sub
 * @property string|null $ua
 * @property int $failures
 */
final class PushSubscription extends OrgModel
{
    use HasEncryptedFields;

    protected $table = 'app.push_subscriptions';

    /** @var list<string> */
    protected $fillable = ['person_id', 'session_id', 'endpoint_hash', 'sub', 'ua', 'failures', 'last_ok_at'];

    /** @var list<string> */
    protected $hidden = ['sub_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sub' => Encrypted::class.':json,bound', 'failures' => 'integer', 'last_ok_at' => 'datetime'];
    }
}
