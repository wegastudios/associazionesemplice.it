<?php

declare(strict_types=1);

namespace App\Modules\Sport\Rules;

use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRuleSet;

/**
 * Le regole del lavoro sportivo che l'ente può cambiare (principio del titolare, 9/12/2026: «le leggi cambiano»). I valori di
 * partenza sono quelli di SportWorkRules; la fonte di ognuno è la norma sulla quale sono scritti, DA FAR CONTROLLARE ai
 * consulenti prima di accendere la funzione.
 */
final class SportFiscalRules implements FiscalRuleSet
{
    public const SECTION = 'Lavoro sportivo';

    public const CONTRIBUTION_THRESHOLD = 'sport.contribution_threshold_cents';

    public const TAX_THRESHOLD = 'sport.tax_threshold_cents';

    public const WITHHOLDING = 'sport.withholding_bp';

    public const VOLUNTEER_FLAT = 'sport.volunteer_flat_cents';

    public const RASD_DAY = 'sport.rasd_day';

    public const FIGURES = 'sport.figure_ente';

    /** @return list<FiscalRule> */
    public function rules(): array
    {
        $norm = 'D.Lgs. 36/2021 (art. 35 e 36) e successive modifiche; da far controllare ai consulenti.';

        $rules = [
            new FiscalRule(self::CONTRIBUTION_THRESHOLD, self::SECTION, 'Compensi annui fino a cui non si pagano contributi previdenziali', 'cents', SportWorkRules::CONTRIBUTION_FREE_CENTS, $norm, 0, 100_000_000),
            new FiscalRule(self::TAX_THRESHOLD, self::SECTION, 'Compensi annui fino a cui non c\'è reddito imponibile', 'cents', SportWorkRules::TAX_FREE_CENTS, $norm, 0, 100_000_000),
            new FiscalRule(self::WITHHOLDING, self::SECTION, 'Ritenuta sulla parte oltre la soglia imponibile (percentuale)', 'bp', SportWorkRules::WITHHOLDING_PERCENT * 100, $norm.' Ritenuta a titolo d\'acconto: interpello Agenzia delle Entrate n. 14/2025.', 0, 10_000),
            new FiscalRule(self::VOLUNTEER_FLAT, self::SECTION, 'Tetto mensile dei rimborsi forfettari ai volontari sportivi', 'cents', SportWorkRules::VOLUNTEER_FLAT_MONTH_CENTS, 'D.Lgs. 36/2021, art. 29; i rimborsi concorrono alla soglia imponibile. Da far controllare ai consulenti.', 0, 10_000_000),
            new FiscalRule(self::RASD_DAY, self::SECTION, 'Giorno del mese successivo entro cui comunicare un rapporto (RASD / UNILAV-Sport)', 'days', 30, 'FAQ del Dipartimento per lo Sport, 19 marzo 2024. Da far controllare ai consulenti.', 1, 31),
        ];
        // Tipi di rapporto e figure: tutti ammessi di partenza; l'ente spegne quelli che non usa.
        // Figure nuove dell'ente (nome libero): una figura aggiunta si tratta come «Altra mansione», senza cambiare i calcoli.
        $rules[] = new FiscalRule(self::FIGURES, self::SECTION, 'Figure aggiunte dall\'associazione', 'list', [], 'D.Lgs. 36/2021, art. 25 (figure del lavoratore sportivo e mansioni necessarie all\'attività). Una figura aggiunta si tratta come «Altra mansione»: stessi calcoli di soglie e ritenuta. Da far controllare ai consulenti.');
        foreach (SportWorkRules::kinds() as $key => $label) {
            $rules[] = new FiscalRule(self::kindKey($key), self::SECTION, 'Tipo di rapporto ammesso: '.$label, 'bool', true, 'D.Lgs. 36/2021, artt. 28-36. Da far controllare ai consulenti.');
        }
        foreach (SportWorkRules::roles() as $key => $label) {
            $rules[] = new FiscalRule(self::roleKey($key), self::SECTION, 'Figura ammessa: '.$label, 'bool', true, 'D.Lgs. 36/2021, art. 25. Da far controllare ai consulenti.');
        }

        return $rules;
    }

    public static function kindKey(string $kind): string
    {
        return 'sport.kind.'.$kind;
    }

    public static function roleKey(string $role): string
    {
        return 'sport.role.'.$role;
    }
}
