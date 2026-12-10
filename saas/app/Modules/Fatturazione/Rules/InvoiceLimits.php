<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Rules;

use App\Modules\Core\Contracts\FiscalRules;

/**
 * I limiti fiscali validi nel giorno della fattura: soglia e importo del bollo, nature ammesse. Si leggono dalle regole
 * fiscali dell'ente con la data del documento («valido dal» vale per la fattura, non per oggi). Senza regole (prove e
 * calcoli puri) valgono i valori di legge di partenza.
 */
final readonly class InvoiceLimits
{
    /** @param list<string> $natures */
    public function __construct(
        public int $stampThreshold = InvoiceTotals::STAMP_THRESHOLD_CENTS,
        public int $stampAmount = InvoiceTotals::STAMP_CENTS,
        public array $natures = InvoiceRules::NATURES,
    ) {}

    public static function at(FiscalRules $rules, string $date): self
    {
        return new self(
            $rules->int(InvoiceFiscalRules::STAMP_THRESHOLD, $date),
            $rules->int(InvoiceFiscalRules::STAMP_AMOUNT, $date),
            array_values(array_filter(InvoiceRules::NATURES, fn (string $n): bool => $rules->bool(InvoiceFiscalRules::natureKey($n), $date))),
        );
    }

    /** Dell'associazione corrente, alla data della fattura. */
    public static function forDate(string $date): self
    {
        return self::at(app(FiscalRules::class), $date);
    }

    /** «77,47» o «2»: un importo in euro per i messaggi. */
    public static function euro(int $cents): string
    {
        return str_replace(',00', '', number_format($cents / 100, 2, ',', ''));
    }
}
