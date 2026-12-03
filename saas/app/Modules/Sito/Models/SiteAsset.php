<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Immagine o allegato caricato dal cliente per un sito.
 *
 * @property string $id
 * @property string $site_id
 * @property string $path
 * @property string $mime
 * @property int $bytes
 * @property int|null $width
 * @property int|null $height
 * @property string $sha256 impronta del file cifrato
 * @property string|null $alt
 * @property CarbonImmutable $created_at
 */
final class SiteAsset extends OrgModel
{
    protected $table = 'sites.site_assets';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['site_id', 'path', 'mime', 'bytes', 'width', 'height', 'alt', 'sha256'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'width' => 'integer', 'height' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
