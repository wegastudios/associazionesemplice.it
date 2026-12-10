<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\FivePerMilleRules;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRuleSet;

/**
 * Le regole fiscali della contabilità che l'ente può cambiare dalla pagina «Regole fiscali» (titolare 9/12/2026). Valori di
 * partenza dalla norma o dalla scelta del gestionale indicata nella fonte. DA FAR CONTROLLARE AI CONSULENTI.
 */
final readonly class ContabilitaFiscalRules implements FiscalRuleSet
{
    public const VAT_REMINDERS = 'iva.promemoria';

    public const VAT_REMINDER_DAYS = 'iva.promemoria_giorni';

    public const FPM_REPORT_MONTHS = 'cinque_per_mille.rendiconto_mesi';

    public const FPM_SEND_THRESHOLD = 'cinque_per_mille.soglia_trasmissione';

    public const FPM_SEND_DAYS = 'cinque_per_mille.trasmissione_giorni';

    public const FPM_PUBLISH = 'cinque_per_mille.pubblicazione';

    public const FPM_PUBLISH_DAYS = 'cinque_per_mille.pubblicazione_giorni';

    public const REFUND_DAY_LIMIT = 'rimborsi.autocertificazione_giorno';

    public const REFUND_MONTH_LIMIT = 'rimborsi.autocertificazione_mese';

    public const FUND_SHARE_DATE = 'fondi.accantonamento';

    public const FUND_SHARE_ACCRUAL = 'competenza';

    public const FUND_ACCOUNT = 'fondi.conto';

    /** Il conto dello stato patrimoniale per ogni scelta di {@see self::FUND_ACCOUNT}. */
    public const FUND_ACCOUNTS = ['fondo' => ChartRules::FUNDS, 'debito' => ChartRules::OTHER_DEBTS, 'risconto' => ChartRules::DEFERRED_INCOME];

    public const ASSET_DISPOSAL_QUOTA = 'cespiti.quota_dismissione';

    public function rules(): array
    {
        $fpm = 'D.P.C.M. 23/7/2020 art. 16';

        return [
            // Titolare 9/12/2026: nell'anno della dismissione si ammortizza fino alla data.
            new FiscalRule(self::ASSET_DISPOSAL_QUOTA, 'Beni e ammortamenti', 'Quota di ammortamento dell\'anno della dismissione fino alla data', 'bool', true,
                'OIC 16 (immobilizzazioni materiali), da verificare per gli ETS'),
            // D32 (titolare 9/12/2026): quando si accantona nel fondo la parte di un incasso anticipato.
            new FiscalRule(self::FUND_SHARE_DATE, 'Fondi', 'Accantonamento di un incasso anticipato', 'choice', self::FUND_SHARE_ACCRUAL,
                'Principio di competenza (D.M. 5/3/2020, modelli di bilancio ETS; decisione del titolare 4/12/2026)', choices: [
                    self::FUND_SHARE_ACCRUAL => 'Nel mese dell\'attività (competenza)',
                    'cassa' => 'Nel giorno dell\'incasso (cassa)',
                ]),
            // D23 (titolare 10/12/2026): il conto lo sceglie il commercialista dell'ente; di partenza quello di sempre.
            new FiscalRule(self::FUND_ACCOUNT, 'Fondi', 'Partita doppia: conto delle quote che si potrebbero dover restituire (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'choice', 'fondo',
                'D.M. 5/3/2020, Mod. A (stato patrimoniale). Cambia solo il conto del passivo: il costo resta in A.6 «Accantonamenti per rischi ed oneri». Da far controllare ai consulenti', choices: [
                    'fondo' => 'Fondo: B.3 Altri fondi per rischi e oneri',
                    'debito' => 'Debito: D.12 Altri debiti',
                    'risconto' => 'Risconto: E Ratei e risconti passivi',
                ]),
            // Rimborsi ai volontari: anche i limiti di legge sono impostabili (titolare 9/12/2026, supera la regola del 5/11).
            new FiscalRule(self::REFUND_DAY_LIMIT, 'Rimborsi ai volontari', 'Autocertificazione: massimo al giorno per volontario', 'cents', RefundRules::DAY_LIMIT_CENTS, 'D.Lgs. 117/2017 (Codice del Terzo settore) art. 17 c. 4', 0, 100_000),
            new FiscalRule(self::REFUND_MONTH_LIMIT, 'Rimborsi ai volontari', 'Autocertificazione: massimo al mese per volontario', 'cents', RefundRules::MONTH_LIMIT_CENTS, 'D.Lgs. 117/2017 (Codice del Terzo settore) art. 17 c. 4', 0, 1_000_000),
            // 5 per mille (titolare 9/12/2026): la pubblicazione la decide il commercialista dell'ente, di partenza sì.
            new FiscalRule(self::FPM_REPORT_MONTHS, '5 per mille', 'Mesi dall\'accredito per redigere il rendiconto', 'months', FivePerMilleRules::REPORT_MONTHS, $fpm.' c. 1', 1, 36),
            new FiscalRule(self::FPM_SEND_THRESHOLD, '5 per mille', 'Contributo da cui il rendiconto si trasmette al Ministero', 'cents', FivePerMilleRules::SEND_THRESHOLD_CENTS, $fpm.' c. 3', 0, 100_000_000),
            new FiscalRule(self::FPM_SEND_DAYS, '5 per mille', 'Giorni dopo la scadenza del rendiconto per trasmetterlo', 'days', FivePerMilleRules::SEND_DAYS, $fpm.' c. 2', 0, 365),
            new FiscalRule(self::FPM_PUBLISH, '5 per mille', 'Pubblicare il rendiconto sul sito dell\'associazione (lo decide il commercialista)', 'bool', true, $fpm.' c. 5'),
            new FiscalRule(self::FPM_PUBLISH_DAYS, '5 per mille', 'Giorni dopo la scadenza della trasmissione per pubblicarlo', 'days', FivePerMilleRules::PUBLISH_DAYS, $fpm.' c. 5', 0, 365),
            // Titolare 9/12/2026: le scadenze IVA restano come promemoria, impostabili e senza rosso; la liquidazione la fa il commercialista.
            new FiscalRule(self::VAT_REMINDERS, 'IVA', 'Promemoria in Bacheca dei periodi IVA da chiudere e passare al commercialista', 'bool', true,
                'Scadenze dei versamenti periodici: DPR 100/1998 art. 1 (mensili), DPR 542/1999 art. 7 (trimestrali); il promemoria è del gestionale'),
            new FiscalRule(self::VAT_REMINDER_DAYS, 'IVA', 'Giorni di anticipo del promemoria IVA', 'days', 10,
                'Scelta del gestionale, non di legge', 0, 60),
        ];
    }
}
