<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use RuntimeException;

/**
 * Registra una fattura ricevuta come spesa in prima nota, solo quando l'operatore conferma (conto, data, modalità e tipo
 * di costo). Il totale è quello della fattura, lordo: l'IVA e i calcoli fiscali restano del commercialista. Le note di
 * credito ricevute non si registrano da qui: si inseriscono a mano in prima nota.
 */
final class InboxLedger
{
    /** Tipi di documento che non si registrano da qui: nota di credito (TD04). */
    private const NOT_REGISTERED = ['TD04'];

    public function __construct(
        private readonly Ledger $ledger,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  string  $kind  general = costo generale, activity = costo di un'attività
     *
     * @throws RuntimeException per le regole della fattura
     * @throws LedgerError per gli errori della prima nota (anno chiuso, conto, data…)
     */
    public function register(string $id, string $accountId, string $date, ?PaymentMethod $method, string $kind): EInvoiceInbox
    {
        $connection = (new EInvoiceInbox)->getConnection();

        return $connection->transaction(function () use ($id, $accountId, $date, $method, $kind): EInvoiceInbox {
            $row = EInvoiceInbox::query()->lockForUpdate()->findOrFail($id);
            if ($row->status === 'registered') {
                throw new RuntimeException('Questa fattura è già nella prima nota.');
            }
            if ($row->parse_error !== null || $row->total_cents === null || $row->total_cents <= 0) {
                throw new RuntimeException('Il totale della fattura non si legge: registra la spesa a mano in prima nota.');
            }
            if (in_array($row->doc_type, self::NOT_REGISTERED, true)) {
                throw new RuntimeException('Una nota di credito ricevuta si registra a mano in prima nota.');
            }
            $category = $this->ledger->categoryFor($kind === 'activity' ? CategoryKind::ActivityCost : CategoryKind::GeneralCost);
            if ($category === null) {
                throw new RuntimeException('Manca la voce di costo in prima nota.');
            }
            $label = $row->number ?? $row->file_name;
            $movement = $this->ledger->recordExpense(new Expense(
                $date, $accountId, $category, $row->total_cents, $method,
                mb_substr('Fattura '.($row->supplier_name ?? 'di un fornitore').' n. '.$label, 0, 200), null,
                mb_substr('FE n. '.$label, 0, 40),
            ));
            $row->update(['status' => 'registered', 'ledger_id' => $movement]);
            $this->audit->record('einvoice.inbox_registered', 'app.einvoice_inbox', $row->id, ['number' => $row->number]);

            return $row;
        });
    }

    /**
     * Toglie la spesa dalla prima nota (storno) e rimette la fattura tra quelle da guardare.
     *
     * @throws RuntimeException
     * @throws LedgerError
     */
    public function unregister(string $id): EInvoiceInbox
    {
        $connection = (new EInvoiceInbox)->getConnection();

        return $connection->transaction(function () use ($id): EInvoiceInbox {
            $row = EInvoiceInbox::query()->lockForUpdate()->findOrFail($id);
            if ($row->ledger_id === null) {
                throw new RuntimeException('Questa fattura non è nella prima nota.');
            }
            if ($this->ledger->liveAmounts([$row->ledger_id]) !== []) {
                $this->ledger->void($row->ledger_id, 'Fattura '.($row->number ?? '').' tolta dalla prima nota');
            }
            $row->update(['status' => 'new', 'ledger_id' => null]);
            $this->audit->record('einvoice.inbox_unregistered', 'app.einvoice_inbox', $row->id, ['number' => $row->number]);

            return $row;
        });
    }

    /** Mette da parte («scarta») una fattura da guardare, o la rimette tra quelle da guardare. */
    public function setIgnored(string $id, bool $ignored): EInvoiceInbox
    {
        $row = EInvoiceInbox::query()->findOrFail($id);
        if ($row->status === 'registered') {
            throw new RuntimeException('È già nella prima nota: toglila prima.');
        }
        $row->update(['status' => $ignored ? 'ignored' : 'new']);

        return $row;
    }
}
