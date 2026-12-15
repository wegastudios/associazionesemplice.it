<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un sito dell'associazione (ogni sito è un add-on): indirizzo di terzo livello, profilo di partenza, specifica in
 * lavorazione e versione pubblicata.
 *
 * @property string $id
 * @property string $org_id
 * @property string $label
 * @property string $subdomain
 * @property CarbonImmutable|null $subdomain_changed_at
 * @property string|null $custom_domain dominio proprio (uno per sito)
 * @property string $profile aps|asd|odv
 * @property string $status draft|published|offline
 * @property array<string, string> $brief risposte del questionario
 * @property array<string, mixed>|null $draft_spec
 * @property bool $stats_enabled statistiche senza cookie accese
 * @property bool $stats_consent le statistiche contano solo chi le accetta
 * @property string $regen_status idle|running|failed: riscrittura con l'AI in coda
 * @property string|null $regen_message
 * @property array<string, mixed>|null $wizard percorso guidato: passo, proposte di schema e feedback
 * @property CarbonImmutable|null $regen_started_at
 * @property string|null $published_version_id
 * @property CarbonImmutable $created_at
 */
final class Site extends OrgModel
{
    protected $table = 'sites.sites';

    /** @var list<string> */
    protected $fillable = ['label', 'subdomain', 'subdomain_changed_at', 'custom_domain', 'profile', 'status', 'draft_spec', 'brief', 'published_version_id', 'stats_enabled', 'stats_consent', 'regen_status', 'regen_message', 'regen_started_at', 'wizard'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'draft_spec' => 'array',
            'brief' => 'array',
            'wizard' => 'array',
            'stats_enabled' => 'boolean',
            'stats_consent' => 'boolean',
            'regen_started_at' => 'immutable_datetime',
            'subdomain_changed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
