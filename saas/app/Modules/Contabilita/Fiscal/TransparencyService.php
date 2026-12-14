<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PublicContributions;
use App\Modules\Contabilita\Rules\TransparencyRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Trasparenza dei contributi pubblici, L. 124/2017 (add-on Fiscale, funzione «transparency»). DA FAR CONTROLLARE AI
 * CONSULENTI prima di accenderla: le fonti di legge stanno in {@see TransparencyRules}.
 *
 * L'associazione sceglie le voci d'entrata dei contributi pubblici. Per ogni anno solare il gestionale somma gli incassi
 * di quelle voci (meno gli storni), li confronta con la soglia e ricorda la pubblicazione entro la scadenza dell'anno
 * dopo, finché l'associazione non la segna come fatta. Soltanto un promemoria: cosa pubblicare lo decide l'ente.
 *
 * @phpstan-type Row array{date: string, description: string, amount: int}
 * @phpstan-type Year array{year: int, rows: list<Row>, total: int, threshold: int, must_publish: bool, due: string, published_on: string|null}
 */
final readonly class TransparencyService implements PublicContributions
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private AddOns $features,
        private FiscalRules $rules,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::Transparency);
    }

    /**
     * Le voci d'entrata attive, con il segno se sono di contributi pubblici.
     *
     * @return list<array{id: string, name: string, public: bool}>
     */
    public function categories(): array
    {
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT c.id, c.name, (t.category_id IS NOT NULL) AS public FROM app.categories c
            LEFT JOIN app.transparency_categories t ON t.org_id = c.org_id AND t.category_id = c.id
            WHERE c.deleted_at IS NULL AND c.kind = ANY (?::text[])
            ORDER BY c.sort_order, c.name
        SQL, ['{'.implode(',', self::incomeKinds()).'}']) as $r) {
            if (is_object($r) && is_string($r->id ?? null) && is_string($r->name ?? null)) {
                $out[] = ['id' => $r->id, 'name' => $r->name, 'public' => (bool) ($r->public ?? false)];
            }
        }

        return $out;
    }

    /**
     * Le voci d'entrata dei contributi pubblici: quelle indicate, le altre tolte.
     *
     * @param  list<string>  $ids
     *
     * @throws LedgerError
     */
    public function saveCategories(array $ids): void
    {
        $known = array_column($this->categories(), 'id');
        foreach ($ids as $id) {
            if (! in_array($id, $known, true)) {
                throw new LedgerError('Voce d\'entrata non trovata.');
            }
        }
        $org = $this->context->require()->id;
        $c = $this->connection();
        $c->transaction(static function () use ($c, $ids, $org): void {
            $old = $c->table('app.transparency_categories');
            ($ids === [] ? $old : $old->whereNotIn('category_id', $ids))->delete();
            foreach (array_unique($ids) as $id) {
                $c->table('app.transparency_categories')->insertOrIgnore(['org_id' => $org, 'category_id' => $id, 'updated_at' => now()]);
            }
        });
        $this->audit->record('transparency.categories_saved', 'transparency', null, ['count' => count(array_unique($ids))]);
    }

    /**
     * I contributi pubblici incassati nell'anno solare, la soglia e la scadenza scelte dall'ente.
     *
     * @return Year
     */
    public function year(int $year): array
    {
        $rows = [];
        $total = 0;
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.tx_date, t.description, t.amount_cents, t.reversal FROM app.transactions t
            JOIN app.transparency_categories p ON p.org_id = t.org_id AND p.category_id = t.category_id
            WHERE t.voided_at IS NULL AND (t.type = 'income' OR t.reversal) AND t.tx_date BETWEEN ?::date AND ?::date
            ORDER BY t.tx_date, t.created_at
        SQL, [$year.'-01-01', $year.'-12-31']) as $r) {
            if (! is_object($r) || ! is_numeric($r->amount_cents ?? null)) {
                continue;
            }
            $amount = ((bool) ($r->reversal ?? false) ? -1 : 1) * (int) $r->amount_cents;
            $total += $amount;
            $rows[] = ['date' => substr(is_string($r->tx_date ?? null) ? $r->tx_date : '', 0, 10), 'description' => is_string($r->description ?? null) ? $r->description : '', 'amount' => $amount];
        }
        $threshold = $this->rules->int(ContabilitaFiscalRules::TRANSPARENCY_THRESHOLD, $year.'-12-31');
        $after = ($year + 1).'-01-01';
        $due = TransparencyRules::due($year, $this->rules->choice(ContabilitaFiscalRules::TRANSPARENCY_DUE_MONTH, $after), $this->rules->int(ContabilitaFiscalRules::TRANSPARENCY_DUE_DAY, $after));
        $published = $this->connection()->table('app.transparency_years')->where('year', $year)->value('published_on');

        return ['year' => $year, 'rows' => $rows, 'total' => $total, 'threshold' => $threshold, 'must_publish' => TransparencyRules::mustPublish($total, $threshold),
            'due' => $due, 'published_on' => is_string($published) ? substr($published, 0, 10) : null];
    }

    /** Segna (o toglie) la pubblicazione dei contributi dell'anno. @throws LedgerError */
    public function published(int $year, ?string $date): void
    {
        $d = null;
        if ($date !== null && $date !== '') {
            $d = self::date($date) ?? throw new LedgerError('Indica la data della pubblicazione.');
            if ($d > $this->today()) {
                throw new LedgerError('La data della pubblicazione non può essere futura.');
            }
        }
        $this->connection()->table('app.transparency_years')->upsert([['org_id' => $this->context->require()->id, 'year' => $year, 'published_on' => $d, 'updated_at' => now()]],
            ['org_id', 'year'], ['published_on', 'updated_at']);
        $this->audit->record($d === null ? 'transparency.unpublished' : 'transparency.published', 'transparency', null, ['year' => $year]);
    }

    /**
     * Avviso per la Bacheca: i contributi dell'anno prima vanno pubblicati, da {@see TransparencyRules::WARN_DAYS} giorni
     * prima della scadenza finché l'associazione non segna la pubblicazione.
     *
     * @return list<array{kind: string, text: string, danger: bool}>
     */
    public function alerts(?string $today = null): array
    {
        $today ??= $this->today();
        if (! $this->enabled()) {
            return [];
        }
        $y = $this->year((int) substr($today, 0, 4) - 1);
        $from = (new DateTimeImmutable($y['due']))->modify('-'.TransparencyRules::WARN_DAYS.' days')->format('Y-m-d');
        if (! $y['must_publish'] || $y['published_on'] !== null || $today < $from) {
            return [];
        }
        $late = $y['due'] < $today;

        return [['kind' => 'publish', 'danger' => $late, 'text' => 'Trasparenza: nel '.$y['year'].' l\'associazione ha incassato contributi pubblici per '.Money::format($y['total'])
            .'. Vanno pubblicati sul sito entro il '.date('d/m/Y', (int) strtotime($y['due'])).($late ? ', scadenza passata' : '')
            .': chiedi al commercialista cosa pubblicare e segna la pubblicazione quando è fatta.']];
    }

    public function count(): int
    {
        $c = $this->connection();

        return $c->table('app.transparency_categories')->count() + $c->table('app.transparency_years')->count();
    }

    /** I dati dell'add-on, per il ritiro: voci scelte e pubblicazioni segnate. La prima nota resta. */
    public function purge(): int
    {
        $c = $this->connection();

        return $c->table('app.transparency_categories')->delete() + $c->table('app.transparency_years')->delete();
    }

    /** @return list<string> */
    private static function incomeKinds(): array
    {
        return [CategoryKind::Membership->value, CategoryKind::ActivityFee->value, CategoryKind::Donation->value, CategoryKind::OtherIncome->value];
    }

    private static function date(string $v): ?string
    {
        $v = trim($v);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $dt !== false && $dt->format('Y-m-d') === $v ? $v : null;
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
