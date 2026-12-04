<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\DuesReceivables;
use App\Modules\Soci\Contracts\Members;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Quote dei soci ancora da incassare, per socio (passo F del piano fiscale; risposte del titolare del 4/12/2026).
 * - Chi è un socio, ha almeno una presenza a lezione nell'anno fiscale e non ha la tessera di quell'anno deve pagarla:
 *   a fine anno la segreteria sceglie dall'elenco e per ognuno nasce un credito verso il socio contro il ricavo delle quote.
 * - Il credito non si storna il primo giorno dell'anno dopo: lo chiude l'incasso della tessera di quell'anno, che in
 *   partita doppia va a ridurre il credito invece che a ricavo (il ricavo non si conta due volte).
 * - Chi non ha presenze non genera quota. Cosa succede al credito quando il socio decade (un anno fiscale in attesa,
 *   poi sospensione automatica) è ancora da decidere: qui non si chiude da solo.
 * Solo con la Contabilità avanzata (partita doppia). Il rendiconto per cassa non cambia. DA FAR CONTROLLARE AI CONSULENTI.
 */
final readonly class MemberReceivables
{
    /** Chiave della proposta delle scritture: «quota:<persona>». */
    public const PREFIX = 'quota:';

    public function __construct(
        private ManualEntries $entries,
        private DoubleEntry $ledger,
        private ActivityParticipants $participants,
        private DuesReceivables $dues,
        private Members $members,
        private AuditLog $audit,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    /** Etichetta della tessera dell'anno fiscale. */
    public function label(int $year): string
    {
        return $this->members->membershipYearLabel($this->ledger->fiscalYear($year)['ends_on']);
    }

    /**
     * I soci con presenze nell'anno senza la tessera di quell'anno e non ancora tra i crediti, con la quota proposta.
     *
     * @return list<array{person_id: string, name: string, cents: int}>
     */
    public function candidates(int $year): array
    {
        $fy = $this->ledger->fiscalYear($year);
        $booked = array_flip(array_column($this->rows($year), 'person_id'));
        $present = array_values(array_filter($this->participants->presentIds($fy['starts_on'], $fy['ends_on']), static fn (string $id): bool => ! isset($booked[$id])));

        return $this->dues->unpaid($present, $this->label($year));
    }

    /**
     * Registra i crediti scelti: una scrittura per socio, alla fine dell'anno. Si accettano solo soci dell'elenco.
     *
     * @param  array<string, int>  $chosen  persona => centesimi
     * @return int le scritture registrate
     *
     * @throws LedgerError
     */
    public function book(int $year, string $code, array $chosen): int
    {
        if ($chosen === []) {
            throw new LedgerError('Scegli almeno un socio.');
        }
        $known = [];
        foreach ($this->candidates($year) as $c) {
            $known[$c['person_id']] = $c['name'];
        }
        $label = $this->label($year);
        $n = 0;
        $this->connection()->transaction(function () use ($year, $code, $chosen, $known, $label, &$n): void {
            foreach ($chosen as $personId => $cents) {
                $name = $known[$personId] ?? throw new LedgerError('Una delle persone scelte non è nell\'elenco: ricarica la pagina.');
                $this->entries->addMemberReceivable($year, 'Quota associativa '.$label.' da incassare', $code, $cents, $personId, $name);
                $n++;
            }
        });
        $this->audit->record('double_entry.member_receivables_booked', 'app.gl_entries', null, ['year' => $year, 'count' => $n]);

        return $n;
    }

    /**
     * I crediti registrati per l'anno, con lo stato: pagato se la tessera di quell'anno ha un incasso valido.
     *
     * @return list<array{entry_id: string, person_id: string, name: string, cents: int, paid: bool}>
     */
    public function rows(int $year): array
    {
        $rows = $this->stored($year);
        if ($rows === []) {
            return [];
        }
        $label = $this->label($year);
        $paid = $this->dues->payments(array_map(static fn (array $r): array => ['person' => $r['person_id'], 'label' => $label], $rows));
        $names = $this->dues->names(array_column($rows, 'person_id'));
        $out = [];
        foreach ($rows as $r) {
            $out[] = $r + ['name' => $names[$r['person_id']] ?? '', 'paid' => isset($paid[$r['person_id'].'|'.$label])];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * Per il libro giornale: l'incasso della tessera che chiude un credito => la parte che va al credito.
     *
     * @return array<string, int>
     */
    public function settlements(): array
    {
        $pairs = [];
        $cents = [];
        foreach ($this->connection()->table('app.gl_entries')->where('template', 'member_receivable')->where('proposal', 'like', self::PREFIX.'%')
            ->whereNull('voided_at')->distinct()->pluck('fiscal_year')->all() as $year) {
            if (! is_numeric($year)) {
                continue;
            }
            $label = $this->label((int) $year);
            foreach ($this->stored((int) $year) as $r) {
                $pairs[] = ['person' => $r['person_id'], 'label' => $label];
                $key = $r['person_id'].'|'.$label;
                $cents[$key] = ($cents[$key] ?? 0) + $r['cents'];
            }
        }
        $out = [];
        foreach ($this->dues->payments($pairs) as $key => $tx) {
            $out[$tx] = ($out[$tx] ?? 0) + ($cents[$key] ?? 0);
        }

        return $out;
    }

    /**
     * Le scritture dei crediti di un anno, non annullate: la persona dalla chiave, l'importo dalla riga in dare.
     *
     * @return list<array{entry_id: string, person_id: string, cents: int}>
     */
    private function stored(int $year): array
    {
        $out = [];
        foreach ($this->connection()->table('app.gl_entries as e')->join('app.gl_entry_lines as l', 'l.entry_id', '=', 'e.id')
            ->where('e.fiscal_year', $year)->where('e.template', 'member_receivable')->where('e.proposal', 'like', self::PREFIX.'%')->whereNull('e.voided_at')
            ->where('l.debit_cents', '>', 0)->get(['e.id', 'e.proposal', 'l.debit_cents']) as $r) {
            if (is_string($r->id ?? null) && is_string($r->proposal ?? null) && is_numeric($r->debit_cents ?? null)) {
                $out[] = ['entry_id' => $r->id, 'person_id' => substr($r->proposal, strlen(self::PREFIX)), 'cents' => (int) $r->debit_cents];
            }
        }

        return $out;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
