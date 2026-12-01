<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Core\Contracts\OrgSettings;

/**
 * Le nove impostazioni delle spese attribuite ai fondi e della quadratura (dal plugin, ProWatch::limits, gruppo
 * «bilancio»), con valori di partenza, minimi e massimi del plugin. Si salvano nelle impostazioni dell'associazione
 * («contabilita.watch_*») e si cambiano dalla pagina «Spese e fondi».
 *
 * @phpstan-type Def array{label: string, unit: string, default: int, min: int, max: int, what: string}
 */
final readonly class WatchSettings
{
    private const PREFIX = 'contabilita.';

    /** @var array<string, Def> */
    public const DEFS = [
        'watch_auto_attribute' => ['label' => 'Attribuzione automatica delle spese ai fondi', 'unit' => 'flag', 'default' => 1, 'min' => 0, 'max' => 1,
            'what' => 'Una spesa documentata (con scontrino o fattura allegati) viene attribuita da sola se ha un beneficiario (chi ha anticipato): ai suoi fondi con documentazione da coprire; se il beneficiario non è un volontario e non ha fondi, tra i fondi con documentazione da coprire. Senza beneficiario non si attribuisce da sola: compare in «Spese senza attribuzione», dove scegli il fondo o «Nessun fondo». Si parte dai fondi dell\'attività della spesa, aperti o già liquidati, poi dai più vecchi, finché i documenti coprono quanto accantonato. Resta annullabile e si può scegliere il fondo a mano.'],
        'watch_auto_default' => ['label' => '«Attribuzione automatica» già spuntata nel modulo delle spese', 'unit' => 'flag', 'default' => 1, 'min' => 0, 'max' => 1,
            'what' => 'Nel modulo di una nuova spesa la spunta «Attribuzione automatica» parte accesa: la spesa si distribuisce da sola tra i fondi con documentazione da coprire. Se lo spegni, la spunta parte spenta e chi registra sceglie ogni volta chi ha anticipato e il fondo.'],
        'watch_lookback_months' => ['label' => 'Quanti mesi guardare indietro negli elenchi dei fondi', 'unit' => 'mesi', 'default' => 24, 'min' => 3, 'max' => 120,
            'what' => 'L\'elenco delle spese documentate non rimborsate considera le spese degli ultimi mesi indicati.'],
        'watch_close_mode' => ['label' => 'Chiusura dell\'anno con rimborsi non documentati', 'unit' => 'scelta', 'default' => 3, 'min' => 0, 'max' => 3,
            'what' => 'A fine anno i rimborsi presi dai fondi devono corrispondere alle spese documentate. Cosa fa la chiusura dell\'anno se qualcuno ha rimborsi senza documenti a copertura: 3 = si ferma e mostra l\'elenco; 2 = chiede una conferma con l\'elenco; 1 = chiude comunque (resta l\'avviso in Bacheca); 0 = nessun controllo.'],
        'watch_recon_tolerance_cents' => ['label' => 'Tolleranza nel confronto tra rimborsi e spese', 'unit' => 'centesimi', 'default' => 100, 'min' => 0, 'max' => 100000,
            'what' => 'Differenza massima, in centesimi (100 = 1,00 €), tra rimborsato e documentato per cui una persona risulta comunque in pari: assorbe gli arrotondamenti.'],
        'watch_recon_alerts' => ['label' => 'Avviso in Bacheca se rimborsi e spese non corrispondono', 'unit' => 'flag', 'default' => 1, 'min' => 0, 'max' => 1,
            'what' => 'Nella Bacheca compare un avviso (non bloccante) con il numero di persone che hanno una differenza tra rimborsato e documentato nell\'anno fiscale in corso. Si ricalcola a ogni apertura, quindi anche a fine mese.'],
        'watch_yearend_lead_months' => ['label' => 'Mesi di avviso fisso delle verifiche di fine anno fiscale', 'unit' => 'mesi', 'default' => 1, 'min' => 1, 'max' => 3,
            'what' => 'Quanti mesi prima dell\'ultimo mese dell\'anno fiscale parte l\'avviso fisso con le discrepanze da verificare. Compare solo se ce ne sono. Con 1 e anno da gennaio a dicembre parte il 1° novembre; con anno da settembre, il 1° luglio.'],
        'watch_yearend_notice_months' => ['label' => 'Mesi di preavviso prima dell\'avviso fisso', 'unit' => 'mesi', 'default' => 3, 'min' => 0, 'max' => 11,
            'what' => 'Nei mesi che precedono la fase dell\'avviso fisso, le stesse discrepanze compaiono già come preavviso. 0 = nessun preavviso.'],
        'watch_yearend_email' => ['label' => 'Promemoria email delle verifiche di fine anno fiscale', 'unit' => 'flag', 'default' => 0, 'min' => 0, 'max' => 1,
            'what' => 'Una email all\'inizio del preavviso e una all\'inizio dell\'avviso fisso ricordano alla segreteria le discrepanze da verificare (se ce ne sono).'],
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
