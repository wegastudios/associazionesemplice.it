<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Richiesta di posto dal sito di chi non è socio (dal plugin, event_requests): new → (approval) → booked, oppure rejected o
 * expired. I dati del modulo stanno cifrati in `applicant`; del collegamento dell'email si tiene solo l'impronta.
 *
 * @property string $id
 * @property string $activity_id
 * @property string|null $session_id
 * @property string|null $person_id
 * @property string|null $booking_id
 * @property array<string, mixed> $applicant
 * @property string $email_hash
 * @property string $token_hash
 * @property string $status new|approval|booked|rejected|expired
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decided_by
 * @property CarbonImmutable|null $deadline
 */
final class PublicRequest extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.public_requests';

    /** @var list<string> */
    protected $fillable = ['activity_id', 'session_id', 'person_id', 'booking_id', 'applicant', 'email_hash', 'token_hash', 'status', 'confirmed_at', 'decided_at', 'decided_by', 'deadline'];

    /** @var list<string> */
    protected $hidden = ['applicant_enc', 'token_hash', 'email_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'applicant' => Encrypted::class.':json',
            'created_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'deadline' => 'immutable_datetime',
        ];
    }

    /** Un campo del modulo come testo ('' se manca). */
    public function field(string $key): string
    {
        $v = $this->applicant[$key] ?? null;

        return is_scalar($v) ? (string) $v : '';
    }
}
