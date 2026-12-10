<?php

declare(strict_types=1);

namespace App\Modules\Core\Org;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Vedi FiscalRules. Con l'interruttore `fiscal_rules` acceso vale la scelta dell'ente (app.fiscal_rules) più recente con
 * «valido dal» non dopo il giorno chiesto; senza scelte, o a interruttore spento, il valore di legge di partenza.
 * Una lettura per associazione, solo se l'interruttore è acceso; si svuota a ogni richiesta, lavoro e comando.
 *
 * @phpstan-import-type Item from FiscalRule
 */
final class OrgFiscalRules implements FiscalRules
{
    /** @var array<string, list<array{id: string, key: string, valid_from: string, value: int|bool|string|list<Item>, set_by: ?string, created_at: string}>> per associazione, dalla più recente */
    private array $loaded = [];

    public function __construct(
        private readonly DefaultFiscalRules $declared,
        private readonly Features $features,
        private readonly OrgContext $context,
        private readonly DatabaseManager $db,
        private readonly AuditLog $audit,
        private readonly CurrentOperator $operator,
    ) {}

    public function all(): array
    {
        return $this->declared->all();
    }

    public function int(string $key, ?string $date = null): int
    {
        $v = $this->value($key, ['cents', 'bp', 'days', 'months'], $date);

        return is_int($v) ? $v : throw new LogicException('Regola fiscale non intera: '.$key);
    }

    public function bool(string $key, ?string $date = null): bool
    {
        $v = $this->value($key, ['bool'], $date);

        return is_bool($v) ? $v : throw new LogicException('Regola fiscale non sì/no: '.$key);
    }

    public function choice(string $key, ?string $date = null): string
    {
        $v = $this->value($key, ['choice'], $date);

        return is_string($v) ? $v : throw new LogicException('Regola fiscale non a scelta: '.$key);
    }

    public function items(string $key, ?string $date = null): array
    {
        $items = FiscalRule::items($this->value($key, ['list'], $date)) ?? throw new LogicException('Regola fiscale non a elenco: '.$key);

        return self::withDefaults($this->rule($key), $items);
    }

    public function itemLabels(string $key): array
    {
        $labels = $this->declared->itemLabels($key);
        if ($this->context->current() === null) {
            return $labels;
        }
        // Dalla scelta più vecchia alla più recente: vale l'ultimo nome.
        foreach (array_reverse($this->choices()) as $c) {
            if ($c['key'] === $key) {
                foreach (FiscalRule::items($c['value']) ?? [] as $item) {
                    $labels[$item['key']] = $item['label'];
                }
            }
        }

        return $labels;
    }

    /**
     * Le voci con in fondo quelle di partenza che mancano (aggiunte dal modulo dopo la scelta dell'ente).
     *
     * @param  list<Item>  $items
     * @return list<Item>
     */
    public static function withDefaults(FiscalRule $rule, array $items): array
    {
        $known = array_column($items, 'key');
        foreach (FiscalRule::items($rule->default) ?? [] as $item) {
            if (! in_array($item['key'], $known, true)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Il valore di partenza per l'associazione corrente: quello della sua tipologia, se la regola ne ha uno.
     *
     * @return int|bool|string|list<Item>
     */
    public function defaultOf(FiscalRule $rule): int|bool|string|array
    {
        if ($rule->byKind === [] || $this->context->current() === null) {
            return $rule->default;
        }
        // Le impostazioni vivono quanto la richiesta, questo servizio quanto il processo: si chiedono ogni volta.
        $kind = app(OrgSettings::class)->get('ente.kind');

        return $rule->defaultFor(is_string($kind) ? $kind : null);
    }

    /** L'ente può scegliere le sue regole (interruttore acceso)? */
    public function editable(): bool
    {
        return $this->context->current() !== null && $this->features->enabled(Feature::FiscalRules);
    }

    /**
     * Le scelte dell'ente, dalla più recente; righe di regole non più dichiarate comprese.
     *
     * @return list<array{id: string, key: string, valid_from: string, value: int|bool|string|list<Item>, set_by: ?string, created_at: string}>
     */
    public function choices(): array
    {
        $org = $this->context->require();
        if (isset($this->loaded[$org->id])) {
            return $this->loaded[$org->id];
        }
        $rows = [];
        foreach ($this->db->connection($org->connection)->table('app.fiscal_rules')->orderByDesc('valid_from')->orderBy('key')->get(['id', 'key', 'valid_from', 'value', 'set_by', 'created_at']) as $r) {
            $raw = is_string($r->value ?? null) ? json_decode($r->value, true, 4, JSON_THROW_ON_ERROR) : null;
            $value = is_int($raw) || is_bool($raw) || is_string($raw) ? $raw : FiscalRule::items($raw);
            if (! is_string($r->id ?? null) || ! is_string($r->key ?? null) || ! is_string($r->valid_from ?? null) || $value === null) {
                continue;
            }
            $rows[] = [
                'id' => $r->id, 'key' => $r->key, 'valid_from' => substr($r->valid_from, 0, 10), 'value' => $value,
                'set_by' => is_string($r->set_by ?? null) ? $r->set_by : null, 'created_at' => is_string($r->created_at ?? null) ? $r->created_at : '',
            ];
        }

        return $this->loaded[$org->id] = $rows;
    }

    /** Sceglie il valore di una regola da un giorno: se c'è già una scelta da quel giorno, la sostituisce. Elenchi: {@see self::setItems()}. */
    public function set(string $key, int|bool|string $value, string $validFrom): void
    {
        $rule = $this->rule($key);
        if (! $rule->accepts($value)) {
            throw new InvalidArgumentException('Valore non valido per «'.$rule->label.'».');
        }
        self::assertDate($validFrom);
        $this->write($key, $value, $validFrom, ['value' => $value]);
    }

    /**
     * Salva le voci di un elenco da un giorno. Una voce nuova arriva con la chiave vuota e la riceve qui. Le voci che ci
     * sono già si rinominano o si spengono, non si tolgono: i dati registrati le citano. Le scelte di un elenco vanno
     * avanti nel tempo: prima dell'ultima non se ne aggiungono, altrimenti una voce nuova sparirebbe alla data dopo.
     *
     * @param  list<Item>  $items
     */
    public function setItems(string $key, array $items, string $validFrom): void
    {
        $rule = $this->rule($key);
        if ($rule->type !== 'list') {
            throw new InvalidArgumentException('«'.$rule->label.'» non è un elenco.');
        }
        self::assertDate($validFrom);
        $org = $this->context->require();
        $this->connection()->transaction(function () use ($org, $rule, $items, $validFrom): void {
            // Due salvataggi insieme: il secondo aspetta e rilegge, così non perde le voci del primo.
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['fiscal_rules:'.$org->id.':'.$rule->key]);
            unset($this->loaded[$org->id]);
            $saved = array_values(array_filter($this->choices(), static fn (array $c): bool => $c['key'] === $rule->key));
            $last = $saved[0] ?? null;
            if ($last !== null && $last['valid_from'] > $validFrom) {
                throw new InvalidArgumentException('C\'è già un elenco valido dal '.date('d/m/Y', (int) strtotime($last['valid_from'])).': scegli quel giorno o uno dopo.');
            }
            $before = array_column(self::withDefaults($rule, $last === null ? [] : FiscalRule::items($last['value']) ?? []), 'key');
            if (array_diff($before, array_column($items, 'key')) !== []) {
                throw new InvalidArgumentException('Una voce già salvata non si toglie: spegnila. Se l\'elenco è cambiato nel frattempo, ricarica la pagina.');
            }
            $new = [];
            foreach ($items as $item) {
                if ($item['key'] !== '' && ! in_array($item['key'], $before, true)) {
                    throw new InvalidArgumentException('Voce dell\'elenco non trovata: ricarica la pagina.');
                }
                $new[] = ['key' => $item['key'] === '' ? 'ente_'.strtolower(Str::random(16)) : $item['key'], 'label' => trim($item['label']), 'active' => $item['active']];
            }
            if (! $rule->accepts($new)) {
                throw new InvalidArgumentException('Ogni voce deve avere un nome diverso, al massimo di '.FiscalRule::MAX_LABEL.' caratteri; le voci possono essere al massimo '.FiscalRule::MAX_ITEMS.'.');
            }
            // Nel registro delle azioni solo le chiavi: i nomi sono testo libero.
            $this->write($rule->key, $new, $validFrom, [
                'items' => array_column($new, 'key'),
                'active' => array_column(array_filter($new, static fn (array $v): bool => $v['active']), 'key'),
            ]);
        });
    }

    private static function assertDate(string $validFrom): void
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $validFrom);
        if ($date === false || $date->format('Y-m-d') !== $validFrom || $validFrom < '2000-01-01' || $validFrom > '2100-12-31') {
            throw new InvalidArgumentException('Data «valido dal» non valida.');
        }
    }

    /**
     * @param  int|bool|string|list<Item>  $value
     * @param  array<string, scalar|list<scalar>>  $details
     */
    private function write(string $key, int|bool|string|array $value, string $validFrom, array $details): void
    {
        $org = $this->context->require();
        $by = $this->operator->get()?->userId;
        $this->db->connection($org->connection)->table('app.fiscal_rules')->upsert(
            [['org_id' => $org->id, 'id' => (string) Str::uuid7(), 'key' => $key, 'valid_from' => $validFrom, 'value' => json_encode($value, JSON_THROW_ON_ERROR), 'set_by' => $by, 'created_at' => now()]],
            ['org_id', 'key', 'valid_from'],
            ['value', 'set_by', 'created_at'],
        );
        $this->audit->record('fiscal_rule.set', 'app.fiscal_rules', null, ['key' => $key, 'valid_from' => $validFrom, ...$details]);
        unset($this->loaded[$org->id]);
    }

    /** Toglie una scelta: da quel giorno torna a valere la scelta precedente, o il valore di legge. */
    public function remove(string $id): void
    {
        $org = $this->context->require();
        $row = null;
        foreach ($this->choices() as $c) {
            if ($c['id'] === $id) {
                $row = $c;
            }
        }
        if ($row === null) {
            throw new InvalidArgumentException('Scelta non trovata.');
        }
        $this->assertNoLostItems($row);
        $this->db->connection($org->connection)->table('app.fiscal_rules')->where('id', $id)->delete();
        $this->audit->record('fiscal_rule.removed', 'app.fiscal_rules', $id, ['key' => $row['key'], 'valid_from' => $row['valid_from']]);
        unset($this->loaded[$org->id]);
    }

    /** Dimentica le letture: a ogni richiesta, lavoro in coda e comando (CoreServiceProvider). */
    public function flush(): void
    {
        $this->loaded = [];
    }

    public function rule(string $key): FiscalRule
    {
        return $this->all()[$key] ?? throw new InvalidArgumentException('Regola fiscale non dichiarata: '.$key);
    }

    /**
     * Togliere la scelta di un elenco non deve far sparire una voce che c'è solo lì: i dati registrati la citano.
     *
     * @param  array{id: string, key: string, valid_from: string, value: int|bool|string|list<Item>, set_by: ?string, created_at: string}  $row
     */
    private function assertNoLostItems(array $row): void
    {
        if (! is_array($row['value'])) {
            return;
        }
        $rule = $this->all()[$row['key']] ?? null;
        $kept = $rule === null ? [] : array_column(FiscalRule::items($rule->default) ?? [], 'key');
        foreach ($this->choices() as $c) {
            if ($c['key'] === $row['key'] && $c['id'] !== $row['id'] && is_array($c['value'])) {
                $kept = [...$kept, ...array_column($c['value'], 'key')];
            }
        }
        if (array_diff(array_column($row['value'], 'key'), $kept) !== []) {
            throw new InvalidArgumentException('Questa scelta ha voci che non ci sono altrove: spegni le voci che non servono invece di toglierla.');
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    /**
     * @param  list<string>  $types
     * @return int|bool|string|list<Item>
     */
    private function value(string $key, array $types, ?string $date): int|bool|string|array
    {
        $rule = $this->all()[$key] ?? throw new LogicException('Regola fiscale non dichiarata: '.$key);
        if (! in_array($rule->type, $types, true)) {
            throw new LogicException('Regola fiscale '.$key.' è di tipo '.$rule->type);
        }
        if (! $this->editable()) {
            return $this->defaultOf($rule);
        }
        $day = $date === null ? now('Europe/Rome')->toDateString() : substr($date, 0, 10);
        foreach ($this->choices() as $c) {
            if ($c['key'] === $key && $c['valid_from'] <= $day && $rule->accepts($c['value'])) {
                return $c['value'];
            }
        }

        return $this->defaultOf($rule);
    }
}
