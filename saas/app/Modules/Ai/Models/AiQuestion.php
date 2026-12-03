<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Una domanda sui dati con la sua risposta (solo numeri aggregati). La domanda è cifrata.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $question
 * @property string|null $metric
 * @property array<string, mixed> $params
 * @property array<string, mixed> $answer
 * @property CarbonImmutable $created_at
 */
final class AiQuestion extends OrgModel
{
    protected $table = 'app.ai_questions';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['user_id', 'question', 'metric', 'params', 'answer'];

    /** @var list<string> */
    protected $hidden = ['question_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['question' => Encrypted::class.':bound', 'params' => 'array', 'answer' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
