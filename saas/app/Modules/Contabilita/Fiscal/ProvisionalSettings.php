<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\OrgSettings;

/**
 * Le cinque impostazioni del rendiconto provvisorio (dal plugin, ProWatch::limits «watch_alerts», «watch_over_pct»,
 * «watch_surplus_pct», «watch_min_months», «watch_snapshots»), con gli stessi valori di partenza, minimi e massimi. Si
 * salvano nelle impostazioni dell'associazione («contabilita.provisional_*»).
 *
 * @phpstan-type Def array{label: string, unit: string, default: int, min: int, max: int, what: string}
 */
final readonly class ProvisionalSettings
{
    private const PREFIX = 'contabilita.';

    /** @var array<string, Def> */
    public const DEFS = [
        'provisional_alerts' => ['label' => 'Avvisi sull\'andamento del rendiconto', 'unit' => 'flag', 'default' => 1, 'min' => 0, 'max' => 1,
            'what' => 'In Bacheca e in questa pagina compare un avviso se, di questo passo, l\'anno si chiude con spese non coperte o con un avanzo troppo alto.'],
        'provisional_over_pct' => ['label' => 'Spese non coperte: soglia', 'unit' => '%', 'default' => 10, 'min' => 1, 'max' => 100,
            'what' => 'Avviso se la stima di fine anno dà uscite superiori alle entrate di più di questa percentuale delle entrate.'],
        'provisional_surplus_pct' => ['label' => 'Avanzo troppo alto: soglia', 'unit' => '%', 'default' => 20, 'min' => 1, 'max' => 300,
            'what' => 'Avviso se la stima di fine anno dà entrate superiori alle uscite di più di questa percentuale delle uscite.'],
        'provisional_min_months' => ['label' => 'Mesi trascorsi prima di fare la stima', 'unit' => 'mesi', 'default' => 3, 'min' => 1, 'max' => 11,
            'what' => 'Nei primi mesi dell\'anno i numeri sono pochi e la stima inganna: gli avvisi partono dopo questi mesi.'],
        'provisional_snapshots' => ['label' => 'Situazione mensile del rendiconto', 'unit' => 'flag', 'default' => 1, 'min' => 0, 'max' => 1,
            'what' => 'A ogni fine mese si salva la situazione: entrate e uscite del mese e dall\'inizio dell\'anno. Resta com\'era, anche se poi si correggono i movimenti.'],
    ];

    public function __construct(private OrgSettings $settings) {}

    /** Il valore, dentro minimo e massimo; quello di partenza se manca o non è valido. */
    public function get(string $key): int
    {
        $def = self::DEFS[$key] ?? null;
        if ($def === null) {
            return 0;
        }
        $v = $this->settings->get(self::PREFIX.$key);
        if (is_bool($v)) {
            $v = (int) $v;
        }

        return is_int($v) ? max($def['min'], min($def['max'], $v)) : $def['default'];
    }

    public function on(string $key): bool
    {
        return $this->get($key) > 0;
    }

    /** @return array<string, int> */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(self::DEFS) as $key) {
            $out[$key] = $this->get($key);
        }

        return $out;
    }

    /** @param  array<string, int>  $values  solo le chiavi note; i valori si riportano dentro minimo e massimo */
    public function save(array $values): void
    {
        foreach ($values as $key => $v) {
            $def = self::DEFS[$key] ?? null;
            if ($def !== null) {
                $this->settings->set(self::PREFIX.$key, max($def['min'], min($def['max'], $v)));
            }
        }
    }
}
