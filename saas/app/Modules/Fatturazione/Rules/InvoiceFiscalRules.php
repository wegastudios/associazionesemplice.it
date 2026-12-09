<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Rules;

use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRuleSet;

/**
 * Le regole fiscali della fattura elettronica che l'ente può cambiare (pagina «Regole fiscali», con «valido dal»):
 * regime del cedente, nature IVA ammesse, soglia e importo del bollo. I valori di partenza sono quelli di legge di oggi,
 * tutti da far controllare ai consulenti prima di accendere la funzione.
 */
final class InvoiceFiscalRules implements FiscalRuleSet
{
    public const REGIME = 'fatturazione.regime';

    public const STAMP_THRESHOLD = 'fatturazione.bollo_soglia';

    public const STAMP_AMOUNT = 'fatturazione.bollo_importo';

    private const SECTION = 'Fatturazione';

    private const CHECK = ' — DA FAR CONTROLLARE AI CONSULENTI';

    /** La chiave della regola «natura ammessa»: «N2.1» → «fatturazione.natura_n2_1». */
    public static function natureKey(string $nature): string
    {
        return 'fatturazione.natura_'.str_replace('.', '_', strtolower($nature));
    }

    /** @return list<FiscalRule> */
    public function rules(): array
    {
        $regimes = [];
        foreach (InvoiceRules::REGIMES as $code) {
            $regimes[$code] = match ($code) {
                'RF01' => 'RF01 (ordinario)',
                'RF19' => 'RF19 (forfettario)',
                default => $code,
            };
        }

        $rules = [
            new FiscalRule(self::REGIME, self::SECTION, 'Regime fiscale del cedente', 'choice', 'RF01', 'Codice RF dello schema FatturaPA'.self::CHECK, choices: $regimes),
            new FiscalRule(self::STAMP_THRESHOLD, self::SECTION, 'Bollo: soglia delle righe senza IVA', 'cents', InvoiceTotals::STAMP_THRESHOLD_CENTS, 'DPR 642/1972, tabella art. 13: bollo oltre 77,47 €'.self::CHECK, min: 0),
            new FiscalRule(self::STAMP_AMOUNT, self::SECTION, 'Bollo: importo', 'cents', InvoiceTotals::STAMP_CENTS, 'DPR 642/1972, art. 13: 2 € per fattura'.self::CHECK, min: 0),
        ];
        foreach (InvoiceRules::NATURES as $nature) {
            $rules[] = new FiscalRule(self::natureKey($nature), self::SECTION, 'Natura IVA '.$nature.' ammessa', 'bool', true, 'Tabella delle nature dello schema FatturaPA (dal 2021 senza N2, N3 e N6 generiche)'.self::CHECK);
        }

        return $rules;
    }
}
