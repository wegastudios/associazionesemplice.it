<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Rules\AttestatoRules;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Attestati di partecipazione: impostazioni di ogni attività e attestati rilasciati. Il numero è progressivo per anno e
 * si riusa per la stessa attività, persona e periodo. Quando una persona viene eliminata (anonimizzata) i suoi attestati
 * si cancellano, come nel plugin.
 */
final readonly class AttestatoService
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private AuditLog $audit, private OrgSettings $orgSettings) {}

    /** @return array{enabled: int, signers: string, signer_person_id: string, min_pct: int, custom_text: string} */
    public function settings(string $activityId): array
    {
        $r = $this->connection()->table('app.attestato_settings')->where('activity_id', $activityId)->first();
        if ($r === null) {
            return AttestatoRules::defaults();
        }

        return AttestatoRules::clean([
            'enabled' => $r->enabled, 'signers' => $r->signers, 'signer_person_id' => $r->signer_person_id,
            'min_pct' => $r->min_pct, 'custom_text' => $r->custom_text,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{enabled: int, signers: string, signer_person_id: string, min_pct: int, custom_text: string}
     *
     * @throws InvalidArgumentException
     */
    public function saveSettings(string $activityId, array $input): array
    {
        $this->requireActivity($activityId);
        $s = AttestatoRules::clean($input);
        if ($s['signer_person_id'] !== '' && ! $this->connection()->table('app.people')->where('id', $s['signer_person_id'])->exists()) {
            throw new InvalidArgumentException('La persona che firma non esiste.');
        }
        $this->connection()->table('app.attestato_settings')->upsert([[
            'org_id' => $this->context->require()->id, 'activity_id' => $activityId, 'enabled' => (bool) $s['enabled'],
            'signers' => $s['signers'], 'signer_person_id' => $s['signer_person_id'] !== '' ? $s['signer_person_id'] : null,
            'min_pct' => $s['min_pct'], 'custom_text' => $s['custom_text'] !== '' ? $s['custom_text'] : null, 'updated_at' => now(),
        ]], ['org_id', 'activity_id'], ['enabled', 'signers', 'signer_person_id', 'min_pct', 'custom_text', 'updated_at']);
        $this->audit->record('attestato.settings', 'app.activities', $activityId, ['enabled' => $s['enabled'], 'min_pct' => $s['min_pct']]);

        return $s;
    }

    /**
     * Rilascia l'attestato (o ritrova quello già rilasciato per lo stesso periodo): il numero resta lo stesso.
     *
     * @return array{id: string, year: int, numero: int, reused: bool}
     *
     * @throws InvalidArgumentException
     */
    public function issue(string $activityId, string $personId, string $from, string $to, string $today, ?string $by = null): array
    {
        [$from, $to] = AttestatoRules::customPeriod($from, $to);
        $this->requireActivity($activityId);
        if (! $this->connection()->table('app.people')->where('id', $personId)->exists()) {
            throw new InvalidArgumentException('La persona non esiste.');
        }
        $year = (int) substr($today, 0, 4);
        $org = $this->context->require()->id;

        return $this->connection()->transaction(function () use ($activityId, $personId, $from, $to, $today, $by, $year, $org): array {
            // Un solo rilascio alla volta per anno, così due numeri uguali non nascono.
            $this->connection()->selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$org.'|attestati|'.$year]);
            $issued = $this->issuedRows();
            $pick = AttestatoRules::pickNumber($issued, $activityId, $personId, $from, $to, $year);
            if ($pick['reused']) {
                $id = $this->connection()->table('app.attestati')->where('activity_id', $activityId)->where('person_id', $personId)
                    ->where('period_from', $from)->where('period_to', $to)->value('id');

                return ['id' => is_string($id) ? $id : '', 'year' => $pick['year'], 'numero' => $pick['numero'], 'reused' => true];
            }
            $id = (string) Str::uuid7();
            $this->connection()->table('app.attestati')->insert([
                'org_id' => $org, 'id' => $id, 'activity_id' => $activityId, 'person_id' => $personId, 'period_from' => $from,
                'period_to' => $to, 'year' => $pick['year'], 'numero' => $pick['numero'], 'issued_on' => $today, 'issued_by' => $by,
            ]);
            $this->audit->record('attestato.issued', 'app.attestati', $id, ['activity_id' => $activityId, 'person_id' => $personId, 'numero' => $pick['numero'], 'year' => $pick['year']]);

            return ['id' => $id, 'year' => $pick['year'], 'numero' => $pick['numero'], 'reused' => false];
        });
    }

    /**
     * @return list<array{id: string, activity_id: string, person_id: string, period_from: string, period_to: string, year: int, numero: int, issued_on: string}>
     */
    public function issuedFor(string $activityId): array
    {
        $out = [];
        foreach ($this->connection()->table('app.attestati')->where('activity_id', $activityId)->orderBy('year')->orderBy('numero')->get() as $r) {
            $out[] = [
                'id' => self::str($r->id), 'activity_id' => self::str($r->activity_id), 'person_id' => self::str($r->person_id),
                'period_from' => substr(self::str($r->period_from), 0, 10), 'period_to' => substr(self::str($r->period_to), 0, 10),
                'year' => is_numeric($r->year) ? (int) $r->year : 0, 'numero' => is_numeric($r->numero) ? (int) $r->numero : 0,
                'issued_on' => substr(self::str($r->issued_on), 0, 10),
            ];
        }

        return $out;
    }

    /**
     * Modello generale dell'associazione: testo di partenza degli attestati e riga in fondo (vuota = nessuna riga).
     *
     * @return array{text: string, footer: string}
     */
    public function template(): array
    {
        $text = $this->orgSettings->get('attestati.text');
        $footer = $this->orgSettings->get('attestati.footer');

        return [
            'text' => is_string($text) && trim($text) !== '' ? $text : AttestatoRules::DEFAULT_TEXT,
            'footer' => is_string($footer) ? $footer : AttestatoRules::DEFAULT_FOOTER,
        ];
    }

    /** Salva il modello generale; il testo vuoto torna a quello di partenza, la riga vuota la toglie. */
    public function saveTemplate(string $text, string $footer): void
    {
        $this->orgSettings->set('attestati.text', AttestatoRules::cleanText($text, AttestatoRules::MAX_TEXT));
        $this->orgSettings->set('attestati.footer', AttestatoRules::cleanText($footer, AttestatoRules::MAX_FOOTER));
        $this->audit->record('attestato.template');
    }

    /** La persona a cui è stato rilasciato l'attestato. */
    public function personOf(string $attestatoId): ?string
    {
        $id = $this->connection()->table('app.attestati')->where('id', $attestatoId)->value('person_id');

        return is_string($id) ? $id : null;
    }

    /** «Cognome Nome» della persona, o null se non esiste. */
    public function personName(string $personId): ?string
    {
        $r = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);
        if ($r === null) {
            return null;
        }

        return trim(self::str($r->last_name).' '.self::str($r->first_name));
    }

    /** Persona eliminata: i suoi attestati si cancellano e non può più firmare. */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        $n = $this->connection()->table('app.attestati')->where('person_id', $event->personId)->delete();
        $s = $this->connection()->table('app.attestato_settings')->where('signer_person_id', $event->personId)->update(['signer_person_id' => null, 'updated_at' => now()]);
        if ($n > 0 || $s > 0) {
            $this->audit->record('person.attestati_deleted', 'app.people', $event->personId, ['attestati' => $n, 'signer' => $s]);
        }
    }

    /** @return list<array{activity_id: string, person_id: string, period_from: string, period_to: string, year: int, numero: int}> */
    private function issuedRows(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.attestati')->get(['activity_id', 'person_id', 'period_from', 'period_to', 'year', 'numero']) as $r) {
            $out[] = [
                'activity_id' => self::str($r->activity_id), 'person_id' => self::str($r->person_id),
                'period_from' => substr(self::str($r->period_from), 0, 10), 'period_to' => substr(self::str($r->period_to), 0, 10),
                'year' => is_numeric($r->year) ? (int) $r->year : 0, 'numero' => is_numeric($r->numero) ? (int) $r->numero : 0,
            ];
        }

        return $out;
    }

    private function requireActivity(string $id): void
    {
        if (! $this->connection()->table('app.activities')->where('id', $id)->exists()) {
            throw new InvalidArgumentException('L\'attività non esiste.');
        }
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
