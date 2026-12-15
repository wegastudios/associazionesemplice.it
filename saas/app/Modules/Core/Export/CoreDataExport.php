<?php

declare(strict_types=1);

namespace App\Modules\Core\Export;

use App\Modules\Core\Access\OrgMembers;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Models\Org;
use App\Modules\Core\Texts\TextCatalog;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Database\DatabaseManager;

/** Operatori, ruoli e impostazioni dell'associazione. */
final readonly class CoreDataExport implements DataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgMembers $members,
    ) {}

    public function files(Operator $operator): array
    {
        $org = Org::query()->findOrFail($operator->orgId);
        $files = [];
        if ($operator->can(Ability::ManageOperators)) {
            $files['operatori.csv'] = Csv::build(['Nome', 'Email', 'Ruolo', 'Verifica in due passaggi'], array_map(
                static fn (array $o): array => [$o['name'], $o['email'], $o['role_label'], $o['two_factor'] ? 'sì' : 'no'],
                $this->members->operators($org),
            ));
            $files['ruoli.csv'] = Csv::build(['Ruolo', 'Permessi', 'Operatori'], array_map(
                static fn (array $r): array => [$r['name'], implode(', ', array_map(static fn (Ability $a): string => $a->label(), $r['abilities'])), $r['members']],
                $this->members->roles($org),
            ));
        }
        $rows = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.settings')->where('key', 'not like', 'ente.%')->orderBy('key')->get(['key', 'value']) as $s) {
            $rows[] = [is_string($s->key ?? null) ? $s->key : '', is_string($s->value ?? null) ? $s->value : ''];
        }
        $files['impostazioni.csv'] = Csv::build(['Impostazione', 'Valore'], $rows);
        $rules = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.fiscal_rules')->orderBy('key')->orderBy('valid_from')->get(['key', 'valid_from', 'value']) as $r) {
            $rules[] = [is_string($r->key ?? null) ? $r->key : '', is_string($r->valid_from ?? null) ? $r->valid_from : '', is_string($r->value ?? null) ? $r->value : ''];
        }
        if ($rules !== []) {
            $files['regole-fiscali.csv'] = Csv::build(['Regola', 'Valido dal', 'Valore'], $rules);
        }

        // Testi personalizzati: si esportano anche a funzione spenta, sono dati dell'associazione.
        $texts = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.custom_texts')->orderBy('key')->get(['key', 'text']) as $t) {
            $key = is_string($t->key ?? null) ? $t->key : '';
            $texts[] = [$key, TextCatalog::all()[$key]['text'] ?? '', is_string($t->text ?? null) ? $t->text : ''];
        }
        if ($texts !== []) {
            $files['testi-personalizzati.csv'] = Csv::build(['Chiave', 'Originale', 'Personalizzato'], $texts);
        }

        return $files;
    }
}
