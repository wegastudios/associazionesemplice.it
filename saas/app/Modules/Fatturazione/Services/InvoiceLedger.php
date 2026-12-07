<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Fatturazione\Data\InvoiceCodec;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Rules\InvoiceTotals;
use RuntimeException;

/**
 * Registra una fattura emessa nella prima nota, quando l'associazione incassa (o restituisce con una nota di credito).
 * Una fattura non è per forza un incasso già avvenuto: si registra a mano, scegliendo conto, data e modalità.
 * Il documento fiscale è la fattura, quindi nessuna ricevuta in più. Gli id dei movimenti restano sulla fattura.
 */
final class InvoiceLedger
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @throws RuntimeException per le regole della fattura
     * @throws LedgerError per gli errori della prima nota (anno chiuso, conto, data…)
     */
    public function register(string $id, string $accountId, string $date, ?PaymentMethod $method, ?string $categoryId): EInvoice
    {
        $connection = (new EInvoice)->getConnection();

        return $connection->transaction(function () use ($id, $accountId, $date, $method, $categoryId): EInvoice {
            $row = EInvoice::query()->lockForUpdate()->findOrFail($id);
            if ($row->seq === null || $row->status === 'rejected') {
                throw new RuntimeException('Si registra solo una fattura emessa e non scartata dallo SDI.');
            }
            if ($row->ledger_ids !== null) {
                throw new RuntimeException('Questa fattura è già nella prima nota.');
            }
            $ref = 'FE n. '.$row->number;

            if ($row->type === 'TD04') {
                $ids = [$this->reversal($row, $accountId, $date, $method, $ref)];
            } else {
                if ($categoryId === null || $categoryId === '') {
                    throw new RuntimeException('Scegli la voce d\'entrata.');
                }
                $lines = [];
                // Entrate per competenza (Contabilità avanzata, 4/12/2026): il mese della fattura, cioè dell'operazione,
                // se viene dopo il mese dell'incasso (incasso anticipato: risconto a fine anno).
                $month = substr($row->issue_date, 0, 7);
                $month = $month > substr($date, 0, 7) && app(AddOns::class)->enabled(Feature::IncomeAccrual) ? $month : null;
                foreach (InvoiceTotals::summary(InvoiceCodec::fromArray($row->invoice)) as $group) {
                    $gross = $group['taxable'] + $group['tax'];
                    if ($gross > 0) {
                        $lines[] = new IncomeLine($categoryId, $gross, 'Fattura '.$row->number, $month, $group['rate'] > 0 ? $group['rate'] : null);
                    }
                }
                if ($lines === []) {
                    throw new RuntimeException('La fattura è a zero: non c\'è niente da registrare.');
                }
                // Niente commissione del conto: dipende da come ha pagato il cliente, che qui non si sa.
                $ids = $this->ledger->recordIncome(new Income($date, $accountId, $lines, $method, null, false, $ref, null, false))['transactions'];
            }

            $row->update(['ledger_ids' => array_values($ids), 'ledger_at' => now()]);
            $this->audit->record('einvoice.ledger_registered', 'app.einvoices', $row->id, ['number' => $row->number, 'movements' => count($ids)]);

            return $row;
        });
    }

    /**
     * Toglie la fattura dalla prima nota (storno dei movimenti): per un errore di registrazione o per una fattura scartata.
     *
     * @throws RuntimeException
     * @throws LedgerError
     */
    public function unregister(string $id): EInvoice
    {
        $connection = (new EInvoice)->getConnection();

        return $connection->transaction(function () use ($id): EInvoice {
            $row = EInvoice::query()->lockForUpdate()->findOrFail($id);
            if ($row->ledger_ids === null) {
                throw new RuntimeException('Questa fattura non è nella prima nota.');
            }
            if (EInvoice::query()->where('related_id', $row->id)->whereNotNull('ledger_ids')->exists()) {
                throw new RuntimeException('Una nota di credito di questa fattura è nella prima nota: togli prima quella.');
            }
            foreach ($row->ledger_ids as $movement) {
                // Stornare un movimento storna anche il suo gruppo: i successivi possono essere già annullati.
                if ($this->ledger->liveAmounts([$movement]) !== []) {
                    $this->ledger->void($movement, 'Fattura '.$row->number.' tolta dalla prima nota');
                }
            }
            $row->update(['ledger_ids' => null, 'ledger_at' => null]);
            $this->audit->record('einvoice.ledger_removed', 'app.einvoices', $row->id, ['number' => $row->number]);

            return $row;
        });
    }

    /** Nota di credito: storno dell'entrata della fattura che corregge (una sola aliquota IVA, cioè un solo movimento). */
    private function reversal(EInvoice $note, string $accountId, string $date, ?PaymentMethod $method, string $ref): string
    {
        $related = $note->related_id === null ? null : EInvoice::query()->find($note->related_id);
        $movements = $related?->ledger_ids;
        if ($movements === null || count($movements) !== 1) {
            throw new RuntimeException('La fattura che la nota corregge deve essere nella prima nota con una sola aliquota IVA; altrimenti registra lo storno a mano in prima nota.');
        }
        $incomeId = $movements[0];

        return $this->ledger->recordExpense(new Expense(
            $date, $accountId, $this->ledger->reversalCategory($incomeId), $note->total_cents, $method,
            'Nota di credito '.$note->number, null, $ref, null, null, false, $incomeId, true,
        ));
    }
}
