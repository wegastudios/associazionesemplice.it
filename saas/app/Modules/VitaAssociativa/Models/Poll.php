<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Una votazione o un sondaggio dei soci (dal plugin, tabella polls). Lo stato (non ancora aperta, aperta, chiusa) si
 * ricava dalle date: vedi Rules\PollRules.
 *
 * @property string $id
 * @property string $kind
 * @property string $title
 * @property string|null $question
 * @property CarbonImmutable $opens_at
 * @property CarbonImmutable $closes_at
 * @property bool $multiple
 * @property int $max_choices
 * @property bool $secret
 * @property bool $show_results
 * @property bool $notify
 * @property string $audience
 * @property string|null $activity_id
 * @property string|null $created_by
 * @property CarbonImmutable|null $deleted_at
 */
final class Poll extends OrgModel
{
    protected $table = 'app.polls';

    /** @var list<string> */
    protected $fillable = ['kind', 'title', 'question', 'opens_at', 'closes_at', 'multiple', 'max_choices', 'secret', 'show_results', 'notify', 'audience', 'activity_id', 'created_by', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'opens_at' => 'immutable_datetime', 'closes_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime',
            'multiple' => 'boolean', 'secret' => 'boolean', 'show_results' => 'boolean', 'notify' => 'boolean', 'max_choices' => 'integer',
        ];
    }
}
