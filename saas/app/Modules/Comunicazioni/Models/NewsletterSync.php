<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;

/**
 * L'ultimo stato mandato alla lista della newsletter per una persona.
 *
 * @property string $id
 * @property string $person_id
 * @property string|null $email
 * @property string|null $hash
 * @property string $status
 * @property string|null $error
 */
final class NewsletterSync extends OrgModel
{
    protected $table = 'app.newsletter_sync';

    /** @var list<string> */
    protected $fillable = ['person_id', 'email', 'hash', 'status', 'error', 'synced_at'];

    /** @var list<string> */
    protected $hidden = ['email_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['email' => Encrypted::class.':bound', 'synced_at' => 'datetime'];
    }
}
