<?php

declare(strict_types=1);

namespace App\Modules\Soci\Export;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\Soci\Models\MedicalCertificate;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\GuardianService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * La parte dei soci nel fascicolo di una persona (dal Privacy::export del plugin): anagrafica, tessere, tutori, ospiti
 * inseriti, consensi e certificati medici (solo tipo e date: il file si chiede a parte).
 */
final readonly class SociPersonData implements PersonDataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private GuardianService $guardians,
    ) {}

    public function sections(string $personId): array
    {
        $p = Person::query()->whereKey($personId)->first();
        if (! $p instanceof Person) {
            return [];
        }
        $s = static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null;
        $address = is_array($p->address) && is_string($p->address['text'] ?? null) ? $p->address['text'] : null;

        $memberships = [];
        foreach ($this->db()->table('app.memberships')->where('person_id', $personId)->whereNull('voided_at')->orderBy('valid_from')->get() as $m) {
            $memberships[] = ['anno' => $s($m->social_year ?? null), 'dal' => $s($m->valid_from ?? null), 'al' => $s($m->valid_to ?? null), 'origine' => ($m->source ?? '') === 'payment' ? 'con incasso' : 'senza incasso'];
        }
        $guests = [];
        foreach (Person::query()->where('host_person_id', $personId)->orderBy('last_name')->get(['first_name', 'last_name', 'phone']) as $g) {
            $guests[] = ['nome' => $g->fullName(), 'cellulare' => $g->phone];
        }
        $consents = [];
        foreach ($this->db()->table('app.consent_events')->where('person_id', $personId)->orderBy('occurred_at')->get() as $c) {
            $consents[] = ['quando' => $s($c->occurred_at ?? null), 'canale' => $s($c->channel ?? null), 'stato' => ($c->granted ?? false) === true ? 'dato' : 'revocato', 'come' => $s($c->source ?? null)];
        }
        $certificates = [];
        foreach (MedicalCertificate::query()->where('person_id', $personId)->orderBy('expires_on')->get() as $c) {
            $certificates[] = ['tipo' => $c->kind, 'medico' => $c->doctor, 'rilasciato_il' => $c->issued_on?->format('Y-m-d'), 'scade_il' => $c->expires_on?->format('Y-m-d'), 'file' => $c->file_name !== null ? 'presente' : 'assente'];
        }

        return [
            'anagrafica' => [
                'tipo' => $p->type->label(),
                'nome' => $p->first_name,
                'cognome' => $p->last_name,
                'email' => $p->email,
                'cellulare' => $p->phone,
                'codice_fiscale' => $p->tax_code,
                'data_di_nascita' => $p->birth_date?->format('Y-m-d'),
                'luogo_di_nascita' => $p->birth_place,
                'indirizzo' => $address,
                'iban' => $p->iban,
                'tessera' => $p->card_number,
                'iscritto_dal' => $p->joined_on?->format('Y-m-d'),
                'uscito_il' => $p->left_on?->format('Y-m-d'),
                'motivo_uscita' => $p->left_reason,
                'note' => $p->notes,
            ],
            'iscrizioni_tessera' => $memberships,
            'tutori' => array_map(static fn (array $g): array => ['nome' => $g['name'], 'email' => $g['email']], $this->guardians->of($personId)),
            'ospiti_inseriti' => $guests,
            'consensi' => $consents,
            'certificati_medici' => $certificates,
        ];
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
