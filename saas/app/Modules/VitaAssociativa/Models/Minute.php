<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un verbale del libro dei verbali (assemblea dei soci o consiglio direttivo). Il numero (progressivo per tipo e anno)
 * si assegna una volta sola, alla creazione.
 *
 * @property string $id
 * @property string $kind
 * @property CarbonImmutable $meeting_date
 * @property string|null $place
 * @property string $title
 * @property string|null $attendees
 * @property string|null $agenda
 * @property string $body
 * @property CarbonImmutable|null $approved_on
 * @property int $number_year
 * @property int $number_seq
 * @property string|null $created_by
 * @property CarbonImmutable|null $deleted_at
 * @property string|null $signed_kind
 * @property string|null $signed_path
 * @property string|null $signed_name
 * @property string|null $signed_mime
 * @property int|null $signed_size
 * @property string|null $signed_sha256
 * @property string|null $signed_info
 * @property CarbonImmutable|null $signed_at
 * @property string|null $signed_by
 * @property CarbonImmutable|null $signed_expired_at
 */
final class Minute extends OrgModel
{
    protected $table = 'app.minutes';

    /** @var list<string> */
    protected $fillable = ['kind', 'meeting_date', 'place', 'title', 'attendees', 'agenda', 'body', 'approved_on', 'number_year', 'number_seq', 'created_by', 'deleted_at', 'signed_kind', 'signed_path', 'signed_name', 'signed_mime', 'signed_size', 'signed_sha256', 'signed_info', 'signed_at', 'signed_by', 'signed_expired_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['meeting_date' => 'immutable_date', 'approved_on' => 'immutable_date', 'deleted_at' => 'immutable_datetime', 'number_year' => 'integer', 'number_seq' => 'integer', 'signed_size' => 'integer', 'signed_at' => 'immutable_datetime', 'signed_expired_at' => 'immutable_datetime'];
    }

    public function number(): string
    {
        return $this->number_seq.'/'.$this->number_year;
    }
}
