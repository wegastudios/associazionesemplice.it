<?php

declare(strict_types=1);

namespace App\Modules\Core\Org;

use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\FiscalRuleSet;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Vedi FiscalRules. Primo passo: i valori di legge di partenza dei moduli, raccolti una volta per processo. Le scelte
 * dell'ente (tabella con «valido dal») arrivano con la pagina «Regole fiscali», dopo il sì del titolare.
 *
 * @phpstan-import-type Item from FiscalRule
 */
final class DefaultFiscalRules implements FiscalRules
{
    /** @var array<string, FiscalRule>|null */
    private ?array $rules = null;

    public function __construct(private readonly Container $app) {}

    /** @return array<string, FiscalRule> */
    public function all(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }
        $out = [];
        foreach ($this->app->tagged(FiscalRuleSet::TAG) as $set) {
            if (! $set instanceof FiscalRuleSet) {
                continue;
            }
            foreach ($set->rules() as $rule) {
                if (isset($out[$rule->key])) {
                    throw new LogicException('Regola fiscale dichiarata due volte: '.$rule->key);
                }
                $out[$rule->key] = $rule;
            }
        }

        return $this->rules = $out;
    }

    public function int(string $key, ?string $date = null): int
    {
        $v = $this->value($key, ['cents', 'bp', 'days', 'months']);

        return is_int($v) ? $v : throw new LogicException('Regola fiscale non intera: '.$key);
    }

    public function bool(string $key, ?string $date = null): bool
    {
        $v = $this->value($key, ['bool']);

        return is_bool($v) ? $v : throw new LogicException('Regola fiscale non sì/no: '.$key);
    }

    public function choice(string $key, ?string $date = null): string
    {
        $v = $this->value($key, ['choice']);

        return is_string($v) ? $v : throw new LogicException('Regola fiscale non a scelta: '.$key);
    }

    public function items(string $key, ?string $date = null): array
    {
        return FiscalRule::items($this->value($key, ['list'])) ?? throw new LogicException('Regola fiscale non a elenco: '.$key);
    }

    public function itemLabels(string $key): array
    {
        return array_column($this->items($key), 'label', 'key');
    }

    /**
     * @param  list<string>  $types
     * @return int|bool|string|list<Item>
     */
    private function value(string $key, array $types): int|bool|string|array
    {
        $rule = $this->all()[$key] ?? throw new LogicException('Regola fiscale non dichiarata: '.$key);
        if (! in_array($rule->type, $types, true)) {
            throw new LogicException('Regola fiscale '.$key.' è di tipo '.$rule->type);
        }

        return $rule->default;
    }
}
