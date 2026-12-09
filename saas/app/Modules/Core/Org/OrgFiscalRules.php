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
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Vedi FiscalRules. Con l'interruttore `fiscal_rules` acceso vale la scelta dell'ente (app.fiscal_rules) più recente con
 * «valido dal» non dopo il giorno chiesto; senza scelte, o a interruttore spento, il valore di legge di partenza.
 * Una lettura per associazione, solo se l'interruttore è acceso; si svuota a ogni richiesta, lavoro e comando.
 */
final class OrgFiscalRules implements FiscalRules
{
    /** @var array<string, list<array{id: string, key: string, valid_from: string, value: int|bool|string, set_by: ?string, created_at: string}>> per associazione, dalla più recente */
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

    /** L'ente può scegliere le sue regole (interruttore acceso)? */
    public function editable(): bool
    {
        return $this->context->current() !== null && $this->features->enabled(Feature::FiscalRules);
    }

    /**
     * Le scelte dell'ente, dalla più recente; righe di regole non più dichiarate comprese.
     *
     * @return list<array{id: string, key: string, valid_from: string, value: int|bool|string, set_by: ?string, created_at: string}>
     */
    public function choices(): array
    {
        $org = $this->context->require();
        if (isset($this->loaded[$org->id])) {
            return $this->loaded[$org->id];
        }
        $rows = [];
        foreach ($this->db->connection($org->connection)->table('app.fiscal_rules')->orderByDesc('valid_from')->orderBy('key')->get(['id', 'key', 'valid_from', 'value', 'set_by', 'created_at']) as $r) {
            $value = is_string($r->value ?? null) ? json_decode($r->value, true, 4, JSON_THROW_ON_ERROR) : null;
            if (! is_string($r->id ?? null) || ! is_string($r->key ?? null) || ! is_string($r->valid_from ?? null) || ! (is_int($value) || is_bool($value) || is_string($value))) {
                continue;
            }
            $rows[] = [
                'id' => $r->id, 'key' => $r->key, 'valid_from' => substr($r->valid_from, 0, 10), 'value' => $value,
                'set_by' => is_string($r->set_by ?? null) ? $r->set_by : null, 'created_at' => is_string($r->created_at ?? null) ? $r->created_at : '',
            ];
        }

        return $this->loaded[$org->id] = $rows;
    }

    /** Sceglie il valore di una regola da un giorno: se c'è già una scelta da quel giorno, la sostituisce. */
    public function set(string $key, int|bool|string $value, string $validFrom): void
    {
        $rule = $this->rule($key);
        if (! $rule->accepts($value)) {
            throw new InvalidArgumentException('Valore non valido per «'.$rule->label.'».');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $validFrom);
        if ($date === false || $date->format('Y-m-d') !== $validFrom || $validFrom < '2000-01-01' || $validFrom > '2100-12-31') {
            throw new InvalidArgumentException('Data «valido dal» non valida.');
        }
        $org = $this->context->require();
        $by = $this->operator->get()?->userId;
        $this->db->connection($org->connection)->table('app.fiscal_rules')->upsert(
            [['org_id' => $org->id, 'id' => (string) Str::uuid7(), 'key' => $key, 'valid_from' => $validFrom, 'value' => json_encode($value, JSON_THROW_ON_ERROR), 'set_by' => $by, 'created_at' => now()]],
            ['org_id', 'key', 'valid_from'],
            ['value', 'set_by', 'created_at'],
        );
        $this->audit->record('fiscal_rule.set', 'app.fiscal_rules', null, ['key' => $key, 'valid_from' => $validFrom, 'value' => $value]);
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

    /** @param  list<string>  $types */
    private function value(string $key, array $types, ?string $date): int|bool|string
    {
        $rule = $this->all()[$key] ?? throw new LogicException('Regola fiscale non dichiarata: '.$key);
        if (! in_array($rule->type, $types, true)) {
            throw new LogicException('Regola fiscale '.$key.' è di tipo '.$rule->type);
        }
        if (! $this->editable()) {
            return $rule->default;
        }
        $day = $date === null ? now('Europe/Rome')->toDateString() : substr($date, 0, 10);
        foreach ($this->choices() as $c) {
            if ($c['key'] === $key && $c['valid_from'] <= $day && $rule->accepts($c['value'])) {
                return $c['value'];
            }
        }

        return $rule->default;
    }
}
