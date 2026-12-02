<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Una comunicazione a un gruppo di persone.
 *
 * @property string $id
 * @property string $subject
 * @property string $body
 * @property string $audience
 * @property string|null $audience_ref
 * @property string|null $audience_date
 * @property string $status
 * @property int $total
 * @property int $sent
 * @property int $failed
 * @property int $no_email
 * @property string $channel
 * @property int $parts
 * @property string|null $created_by
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
final class Broadcast extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.broadcasts';

    /** @var list<string> */
    protected $fillable = ['subject', 'body', 'audience', 'audience_ref', 'audience_date', 'status', 'total', 'sent', 'failed', 'no_email', 'created_by', 'finished_at', 'channel', 'parts'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['total' => 'integer', 'sent' => 'integer', 'failed' => 'integer', 'no_email' => 'integer', 'parts' => 'integer', 'created_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
