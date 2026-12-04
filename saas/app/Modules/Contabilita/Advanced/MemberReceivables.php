<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\DuesReceivables;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberSuspended;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Quote dei soci ancora da incassare, per socio (passo F del piano fiscale; risposte del titolare del 4/12/2026).
 * - Chi è un socio, ha almeno una presenza a lezione nell'anno fiscale e non ha la tessera di quell'anno deve pagarla:
 *   a fine anno la segreteria sceglie dall'elenco e per ognuno nasce un credito verso il socio contro il ricavo delle quote.
 * - Il credito non si storna il primo giorno dell'anno dopo: lo chiude l'incasso della tessera di quell'anno, che in
 *   partita doppia va a ridurre il credito invece che a ricavo (il ricavo non si conta due volte).
 * - Chi non ha presenze non genera quota.
 * - Quando il socio viene sospeso da solo (un anno fiscale in attesa, decisione del titolare 4/12/2026) il credito non
 *   pagato si chiude contro perdite su crediti, alla data della sospensione (l'ultimo giorno dell'anno in attesa, per
 *   competenza); se quell'anno è chiuso, nel primo anno aperto come rettifica con l'anno di competenza (risposta Q-B).
 *   Se poi il socio paga, l'incasso è una sopravvenienza attiva.
 * Solo con la Contabilità avanzata (partita doppia). Il rendiconto per cassa non cambia. DA FAR CONTROLLARE AI CONSULENTI.
 */
final readonly class MemberReceivables
{
    /** Chiave della proposta delle scritture: «quota:<persona>». */
    public const PREFIX = 'quota:';

    /** Chiave della scrittura che chiude un credito come perdita: «perdita:<scrittura del credito>». */
    public const LOSS = 'perdita:';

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
     * I crediti registrati per l'anno, con lo stato: pagato se la tessera di quell'anno ha un incasso valido; chiuso
     * come perdita se il socio è stato sospeso prima di pagare.
     *
     * @return list<array{entry_id: string, person_id: string, cents: int, lost: bool, name: string, paid: bool}>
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
     * Per il libro giornale: l'incasso della tessera che chiude un credito => la parte e il conto da usare invece del ricavo
     * (il credito; la sopravvenienza attiva se il credito era già chiuso come perdita).
     *
     * @return array<string, array{cents: int, code: string}>
     */
    public function settlements(): array
    {
        $pairs = [];
        $parts = [];
        foreach ($this->connection()->table('app.gl_entries')->where('template', 'member_receivable')->where('proposal', 'like', self::PREFIX.'%')
            ->whereNull('voided_at')->distinct()->pluck('fiscal_year')->all() as $year) {
            if (! is_numeric($year)) {
                continue;
            }
            $label = $this->label((int) $year);
            foreach ($this->stored((int) $year) as $r) {
                $pairs[] = ['person' => $r['person_id'], 'label' => $label];
                $parts[$r['person_id'].'|'.$label] = ['cents' => $r['cents'], 'code' => $r['lost'] ? ChartRules::CONTINGENT_GAIN : ChartRules::MEMBER_RECEIVABLE];
            }
        }
        $out = [];
        foreach ($this->dues->payments($pairs) as $key => $tx) {
            if (isset($parts[$key])) {
                $out[$tx] = $parts[$key];
            }
        }

        return $out;
    }

    /** Socio sospeso da solo: i suoi crediti non pagati si chiudono come perdita. */
    public function onSuspended(MemberSuspended $event): void
    {
        if ($this->ledger->enabled()) {
            $this->closeAsLoss($event->personId, $event->date);
        }
    }

    /**
     * Chiude come perdita i crediti non pagati del socio, alla data (o nel primo anno aperto, come rettifica, se l'anno di
     * quella data è chiuso).
     *
     * @return int i crediti chiusi
     */
    public function closeAsLoss(string $personId, string $date): int
    {
        $years = $this->connection()->table('app.gl_entries')->where('template', 'member_receivable')->where('proposal', self::PREFIX.$personId)
            ->whereNull('voided_at')->distinct()->pluck('fiscal_year')->all();
        $target = $this->openYearFor($date);
        if ($target === null) {
            return 0;
        }
        $name = $this->dues->names([$personId])[$personId] ?? '';
        $n = 0;
        foreach ($years as $year) {
            if (! is_numeric($year)) {
                continue;
            }
            foreach ($this->rows((int) $year) as $r) {
                if ($r['person_id'] !== $personId || $r['paid'] || $r['lost']) {
                    continue;
                }
                $label = $this->label((int) $year);
                $description = 'Quota associativa '.$label.' non pagata: socio sospeso'.($target['rettifica'] ? ' (rettifica di competenza dell\'anno '.$target['competence'].')' : '');
                $this->entries->addReceivableLoss($target['year'], $target['date'], $description, $r['cents'], $r['entry_id'], $name);
                $n++;
            }
        }
        if ($n > 0) {
            $this->audit->record('double_entry.member_receivable_lost', 'app.gl_entries', null, ['person_id' => $personId, 'count' => $n, 'date' => $target['date']]);
        }

        return $n;
    }

    /**
     * L'anno fiscale e la data della scrittura: quelli della data se l'anno è aperto; altrimenti il primo giorno del primo
     * anno aperto dopo, come rettifica (risposta del titolare a Q-B, 4/12/2026). Null se non c'è un anno aperto.
     *
     * @return array{year: int, date: string, rettifica: bool, competence: int}|null
     */
    private function openYearFor(string $date): ?array
    {
        $competence = null;
        $first = null;
        foreach ($this->ledger->years() as $y) {
            if ($y['starts_on'] <= $date && $y['ends_on'] >= $date) {
                $competence = $y;
            }
            if ($y['status'] === 'open' && $y['starts_on'] > $date && ($first === null || $y['starts_on'] < $first['starts_on'])) {
                $first = $y;
            }
        }
        if ($competence === null) {
            return null;
        }
        if ($competence['status'] === 'open') {
            return ['year' => $competence['year'], 'date' => $date, 'rettifica' => false, 'competence' => $competence['year']];
        }

        return $first === null ? null : ['year' => $first['year'], 'date' => $first['starts_on'], 'rettifica' => true, 'competence' => $competence['year']];
    }

    /**
     * Le scritture dei crediti di un anno, non annullate: la persona dalla chiave, l'importo dalla riga in dare, e se il
     * credito è già chiuso come perdita.
     *
     * @return list<array{entry_id: string, person_id: string, cents: int, lost: bool}>
     */
    private function stored(int $year): array
    {
        $c = $this->connection();
        $lost = [];
        foreach ($c->table('app.gl_entries')->where('template', 'member_receivable_loss')->where('proposal', 'like', self::LOSS.'%')->whereNull('voided_at')->pluck('proposal') as $p) {
            if (is_string($p)) {
                $lost[substr($p, strlen(self::LOSS))] = true;
            }
        }
        $out = [];
        foreach ($c->table('app.gl_entries as e')->join('app.gl_entry_lines as l', 'l.entry_id', '=', 'e.id')
            ->where('e.fiscal_year', $year)->where('e.template', 'member_receivable')->where('e.proposal', 'like', self::PREFIX.'%')->whereNull('e.voided_at')
            ->where('l.debit_cents', '>', 0)->get(['e.id', 'e.proposal', 'l.debit_cents']) as $r) {
            if (is_string($r->id ?? null) && is_string($r->proposal ?? null) && is_numeric($r->debit_cents ?? null)) {
                $out[] = ['entry_id' => $r->id, 'person_id' => substr($r->proposal, strlen(self::PREFIX)), 'cents' => (int) $r->debit_cents, 'lost' => isset($lost[$r->id])];
            }
        }

        return $out;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
