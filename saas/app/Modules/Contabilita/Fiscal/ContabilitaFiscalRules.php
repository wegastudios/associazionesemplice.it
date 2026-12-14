<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\FivePerMilleRules;
use App\Modules\Contabilita\Rules\L398Rules;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Contabilita\Rules\TransparencyRules;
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

    public const FUND_COST = 'fondi.costo';

    public const FUND_COST_REVENUE = 'proventi';

    public const FUND_RELEASE = 'fondi.liberato';

    public const FUND_RELEASE_GAIN = 'ricavi';

    public const L398_CAP = 'legge_398.limite';

    public const L398_WARN = 'legge_398.avviso';

    public const L398_FIXED = 'legge_398.avviso_fisso';

    public const TRANSPARENCY_THRESHOLD = 'trasparenza.soglia';

    public const TRANSPARENCY_DUE_MONTH = 'trasparenza.scadenza_mese';

    public const TRANSPARENCY_DUE_DAY = 'trasparenza.scadenza_giorno';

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
            new FiscalRule(self::FUND_ACCOUNT, 'Fondi', 'Partita doppia: conto dei fondi per i rimborsi ai volontari (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'choice', 'fondo',
                'D.M. 5/3/2020, Mod. A (stato patrimoniale). Cambia solo il conto del passivo: il costo si sceglie a parte, qui sotto. Da far controllare ai consulenti', choices: [
                    'fondo' => 'Fondo: B.3 Altri fondi per rischi e oneri',
                    'debito' => 'Debito: D.12 Altri debiti',
                    'risconto' => 'Risconto: E Ratei e risconti passivi',
                ]),
            // D23, seconda parte (titolare 10/12/2026): anche costo e parte liberata li sceglie il commercialista. I valori di
            // partenza sono uguali per ogni tipologia di ente finché i consulenti non indicano differenze (byKind).
            new FiscalRule(self::FUND_COST, 'Fondi', 'Partita doppia: costo della parte messa da parte per i rimborsi ai volontari (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'choice', 'accantonamento',
                'D.M. 5/3/2020, Mod. B (rendiconto gestionale). Il risultato dell\'anno non cambia. Le somme senza un incasso collegato, come quelle messe da parte a mano, restano in A.6. Da far controllare ai consulenti', choices: [
                    'accantonamento' => 'A.6 Accantonamenti per rischi ed oneri',
                    self::FUND_COST_REVENUE => 'In meno dai proventi da cui viene la somma',
                ]),
            new FiscalRule(self::FUND_RELEASE, 'Fondi', 'Partita doppia: parte liberata dei fondi per i rimborsi ai volontari (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'choice', 'riduzione',
                'D.M. 5/3/2020, Mod. B (rendiconto gestionale). Il risultato dell\'anno non cambia. Da far controllare ai consulenti', choices: [
                    'riduzione' => 'In meno dalla voce usata per metterla da parte',
                    self::FUND_RELEASE_GAIN => 'A.10 Altri ricavi, rendite e proventi',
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
            // L. 398 (titolare 9/12/2026: anche le soglie di legge sono dell'ente). Vale il valore al 31/12 dell'anno solare.
            new FiscalRule(self::L398_CAP, 'Regime L.398', 'Limite dei proventi commerciali dell\'anno', 'cents', L398Rules::CAP,
                'L. 398/1991 art. 1 c. 1. Superato il limite, il regime cessa dal mese dopo: lo valuta il commercialista', 0, 10_000_000_000),
            new FiscalRule(self::L398_WARN, 'Regime L.398', 'Avviso che si può chiudere, dai proventi dell\'anno di', 'cents', L398Rules::WARN_FROM,
                'Scelta del gestionale, non di legge (decisione del titolare 3/12/2026)', 0, 10_000_000_000),
            new FiscalRule(self::L398_FIXED, 'Regime L.398', 'Avviso che resta fino a fine anno, dai proventi dell\'anno di', 'cents', L398Rules::FIXED_FROM,
                'Scelta del gestionale, non di legge (decisione del titolare 3/12/2026)', 0, 10_000_000_000),
            // Trasparenza dei contributi pubblici: soglia al 31/12 dell'anno dei contributi, scadenza al 1/1 dell'anno dopo.
            new FiscalRule(self::TRANSPARENCY_THRESHOLD, 'Trasparenza', 'Contributi pubblici dell\'anno da cui vanno pubblicati', 'cents', TransparencyRules::THRESHOLD_CENTS,
                'L. 124/2017 art. 1 c. 125. Da far controllare ai consulenti: soglia sul totale dell\'anno o per ente erogante', 0, 10_000_000_000),
            new FiscalRule(self::TRANSPARENCY_DUE_MONTH, 'Trasparenza', 'Mese della scadenza della pubblicazione, nell\'anno dopo', 'choice', TransparencyRules::DUE_MONTH,
                'L. 124/2017 art. 1 c. 125, termine del 30 giugno dal DL 34/2019 art. 35', choices: TransparencyRules::months()),
            new FiscalRule(self::TRANSPARENCY_DUE_DAY, 'Trasparenza', 'Giorno della scadenza della pubblicazione', 'days', TransparencyRules::DUE_DAY,
                'L. 124/2017 art. 1 c. 125, termine del 30 giugno dal DL 34/2019 art. 35', 1, 31),
            // Titolare 9/12/2026: le scadenze IVA restano come promemoria, impostabili e senza rosso; la liquidazione la fa il commercialista.
            new FiscalRule(self::VAT_REMINDERS, 'IVA', 'Promemoria in Bacheca dei periodi IVA da chiudere e passare al commercialista', 'bool', true,
                'Scadenze dei versamenti periodici: DPR 100/1998 art. 1 (mensili), DPR 542/1999 art. 7 (trimestrali); il promemoria è del gestionale'),
            new FiscalRule(self::VAT_REMINDER_DAYS, 'IVA', 'Giorni di anticipo del promemoria IVA', 'days', 10,
                'Scelta del gestionale, non di legge', 0, 60),
        ];
    }
}
