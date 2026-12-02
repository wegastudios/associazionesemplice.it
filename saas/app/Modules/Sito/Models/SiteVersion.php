<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Copia numerata della specifica di un sito, fatta a ogni pubblicazione: il ritorno indietro è immediato.
 *
 * @property string $id
 * @property string $site_id
 * @property int $number
 * @property array<string, mixed> $spec
 * @property string|null $note
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class SiteVersion extends OrgModel
{
    protected $table = 'sites.site_versions';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['site_id', 'number', 'spec', 'note', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['number' => 'integer', 'spec' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
