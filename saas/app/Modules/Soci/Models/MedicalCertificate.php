<?php

declare(strict_types=1);

namespace App\Modules\Soci\Models;

use App\Modules\Audit\Contracts\Audited;
use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;
use App\Modules\Soci\Contracts\CertificateKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Certificato medico: dato sanitario. Tipo, medico e nome del file sono cifrati e marcati «health»: ogni lettura
 * finisce nel registro delle azioni.
 *
 * Un certificato cancellato (a mano, per conservazione o con la persona) resta solo come traccia vuota: file, tipo,
 * medico e date azzerati, con il perché in $purge_reason (decisione D1 di Audit). Le righe cancellate sono fuori da
 * ogni lettura del modello (SoftDeletes): tipo e date sono vuoti solo lì.
 *
 * @property string $id
 * @property string $person_id
 * @property string|null $kind
 * @property string|null $doctor
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $expires_on
 * @property string|null $file_path
 * @property string|null $file_name
 * @property string|null $file_mime
 * @property int|null $file_size
 * @property string|null $file_sha256
 * @property string|null $purge_reason
 * @property CarbonImmutable|null $keep_until
 * @property CarbonImmutable|null $deleted_at
 */
final class MedicalCertificate extends OrgModel
{
    use Audited;
    use SoftDeletes;

    /** Perché un certificato è stato cancellato (purge_reason). */
    public const PURGE_PERSON = 'person_deleted';

    public const PURGE_REPLACED = 'replaced';

    public const PURGE_EXPIRED = 'expired';

    public const PURGE_MANUAL = 'manual';

    protected $table = 'app.medical_certs';

    /** @var list<string> */
    protected $fillable = ['person_id', 'kind', 'doctor', 'issued_on', 'expires_on', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256', 'created_by'];

    /** @var list<string> */
    protected $hidden = ['kind_enc', 'doctor_enc', 'file_name_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => Encrypted::class.':health',
            'doctor' => Encrypted::class.':health',
            'file_name' => Encrypted::class.':health',
            'issued_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'keep_until' => 'immutable_date',
            'file_size' => 'integer',
        ];
    }

    public function kindLabel(): string
    {
        if ($this->kind === null) {
            return '';
        }

        return CertificateKind::tryFrom($this->kind)?->label() ?? $this->kind;
    }
}
