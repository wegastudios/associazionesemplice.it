<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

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

    public function rules(): array
    {
        return [
            // Titolare 9/12/2026: le scadenze IVA restano come promemoria, impostabili e senza rosso; la liquidazione la fa il commercialista.
            new FiscalRule(self::VAT_REMINDERS, 'IVA', 'Promemoria in Bacheca dei periodi IVA da chiudere e passare al commercialista', 'bool', true,
                'Scadenze dei versamenti periodici: DPR 100/1998 art. 1 (mensili), DPR 542/1999 art. 7 (trimestrali); il promemoria è del gestionale'),
            new FiscalRule(self::VAT_REMINDER_DAYS, 'IVA', 'Giorni di anticipo del promemoria IVA', 'days', 10,
                'Scelta del gestionale, non di legge', 0, 60),
        ];
    }
}
