<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Una convenzione per i soci (dal plugin, tabella conventions).
 *
 * @property string $id
 * @property string $name
 * @property string $category
 * @property string $benefit
 * @property string $terms
 * @property CarbonImmutable|null $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property string $address
 * @property string $phone
 * @property string $email
 * @property string $website
 * @property string $audience
 * @property string $types
 * @property bool $is_public
 * @property string $code
 * @property CarbonImmutable|null $announced_at
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $deleted_at
 * @property string|null $image_path
 * @property string|null $image_name
 * @property string|null $image_mime
 * @property int|null $image_size
 * @property string|null $image_sha256
 */
final class Convention extends OrgModel
{
    protected $table = 'app.conventions';

    /** @var list<string> */
    protected $fillable = ['name', 'category', 'benefit', 'terms', 'valid_from', 'valid_to', 'address', 'phone', 'email', 'website', 'audience', 'types', 'is_public', 'code', 'announced_at', 'archived_at', 'deleted_at', 'image_path', 'image_name', 'image_mime', 'image_size', 'image_sha256'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date', 'valid_to' => 'immutable_date', 'is_public' => 'boolean',
            'announced_at' => 'immutable_datetime', 'archived_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime', 'image_size' => 'integer',
        ];
    }
}
