<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Cifratura\Contracts\HasEncryptedFields;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Chiavi VAPID dell'associazione per le notifiche push: la pubblica va al browser, la privata resta cifrata e non esce mai.
 *
 * @property string $id
 * @property string $public_key
 * @property string $private_key
 */
final class PushKeys extends OrgModel
{
    use HasEncryptedFields;

    protected $table = 'app.push_keys';

    /** @var list<string> */
    protected $fillable = ['public_key', 'private_key'];

    /** @var list<string> */
    protected $hidden = ['private_key_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['private_key' => Encrypted::class.':bound'];
    }
}
