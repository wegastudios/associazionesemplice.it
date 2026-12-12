<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Contracts\SdiState;
use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\InvoiceCodec;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Rules\InvoiceLimits;
use App\Modules\Fatturazione\Rules\InvoiceRules;
use App\Modules\Fatturazione\Rules\InvoiceTotals;
use App\Modules\Fatturazione\Xml\FatturaPaBuilder;
use App\Modules\Fatturazione\Xml\SchemaValidator;
use RuntimeException;

/**
 * Ciclo di vita di una fattura: bozza → emessa (numero, XML, immutabile) → inviata al ponte → notifiche dello SDI.
 * Una fattura emessa non si modifica: si corregge con una nota di credito. Lavora sull'associazione corrente.
 * Il numero è progressivo per associazione, anno e tipo (fatture «n/AAAA», note di credito «NCn/AAAA»).
 */
final class EInvoiceService
{
    public function __construct(
        private readonly OrgContext $context,
        private readonly SdiBridge $bridge,
        private readonly QuotaService $quota,
        private readonly AuditLog $audit,
    ) {}

    /** Salva una bozza (anche incompleta: i controlli si fanno all'emissione). */
    public function createDraft(Invoice $invoice, ?string $relatedId = null, ?string $createdBy = null): EInvoice
    {
        $year = (int) substr($invoice->date, 0, 4);

        return EInvoice::create([
            'year' => $year, 'type' => $invoice->type, 'issue_date' => $invoice->date, 'status' => 'draft',
            'total_cents' => InvoiceTotals::total($invoice), 'invoice' => InvoiceCodec::toArray($invoice),
            'related_id' => $relatedId, 'created_by' => $createdBy,
        ]);
    }

    /**
     * Emette la bozza: controlli formali, numero, XML validato con lo schema ufficiale. Da qui in poi non cambia.
     *
     * @throws InvoiceInvalid
     */
    public function issue(string $id): EInvoice
    {
        $connection = (new EInvoice)->getConnection();

        return $connection->transaction(function () use ($id, $connection): EInvoice {
            $row = EInvoice::query()->lockForUpdate()->findOrFail($id);
            if ($row->status !== 'draft') {
                throw new RuntimeException('La fattura è già stata emessa.');
            }
            $org = $this->context->require()->id;
            $connection->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['einvoice:'.$org]);

            $max = EInvoice::query()->where('year', $row->year)->where('type', $row->type)->max('seq');
            $seq = (is_numeric($max) ? (int) $max : 0) + 1;
            $number = ($row->type === 'TD04' ? 'NC' : '').$seq.'/'.$row->year;
            $issued = (int) EInvoice::query()->whereNotNull('seq')->count() + 1;
            $progressive = strtoupper(str_pad(base_convert((string) $issued, 10, 36), 5, '0', STR_PAD_LEFT));

            $data = $row->invoice;
            $data['number'] = $number;
            $invoice = InvoiceCodec::fromArray($data);
            $limits = InvoiceLimits::forDate($invoice->date);
            $errors = InvoiceRules::validate($invoice, $limits);
            if ($errors !== []) {
                throw new InvoiceInvalid($errors);
            }
            $xml = FatturaPaBuilder::build($invoice, $progressive, $limits);
            $schemaErrors = SchemaValidator::validate($xml);
            if ($schemaErrors !== []) {
                throw new InvoiceInvalid($schemaErrors);
            }

            $row->update([
                'seq' => $seq, 'number' => $number, 'status' => 'issued', 'xml' => $xml, 'invoice' => InvoiceCodec::toArray($invoice),
                'file_name' => FatturaPaBuilder::fileName($invoice, $progressive), 'total_cents' => InvoiceTotals::total($invoice),
            ]);
            $this->event($row, 'issued', $number);
            $this->audit->record('einvoice.issued', 'app.einvoices', $row->id, ['number' => $number, 'type' => $row->type, 'total_cents' => $row->total_cents]);

            return $row;
        });
    }

    /**
     * Consegna la fattura emessa al ponte. Oltre la quota si blocca con un messaggio chiaro. Se il ponte non risponde la
     * fattura resta «emessa», si può riprovare (l'invio è idempotente) e la quota non si consuma.
     *
     * @throws QuotaExceeded
     * @throws SdiBridgeError
     */
    public function send(string $id): EInvoice
    {
        $row = EInvoice::query()->findOrFail($id);
        if ($row->status !== 'issued') {
            throw new RuntimeException($row->status === 'draft' ? 'Prima emetti la fattura.' : 'La fattura è già stata inviata.');
        }
        if ($row->xml === null) {
            throw new RuntimeException('Il file della fattura è stato cancellato a fine conservazione: non si può inviare.');
        }
        $year = (int) now('Europe/Rome')->format('Y');
        $this->quota->assertCanSend($year);

        try {
            $bridgeId = $this->bridge->send($this->context->require()->id, $row->id, (string) $row->file_name, (string) $row->xml);
        } catch (SdiBridgeError $e) {
            $row->update(['last_error' => $e->getMessage()]);
            $this->event($row, 'send_failed', $e->errorCode.': '.$e->getMessage());

            throw $e;
        }
        $row->update(['status' => 'queued', 'bridge_id' => $bridgeId, 'last_error' => null]);
        $this->quota->recordSent($row, $year);
        $this->event($row, 'queued', $bridgeId);
        $this->audit->record('einvoice.sent', 'app.einvoices', $row->id, ['number' => $row->number]);

        return $row;
    }

    /** Chiede al ponte lo stato di una fattura inviata e lo registra, se è cambiato. */
    public function refresh(string $id): EInvoice
    {
        $row = EInvoice::query()->findOrFail($id);
        if ($row->bridge_id === null || ! in_array($row->status, ['queued', 'sent', 'delivered'], true)) {
            return $row;
        }
        $status = $this->bridge->status($this->context->require()->id, $row->bridge_id);
        if ($status->state->value === $row->status) {
            return $row;
        }
        $failed = in_array($status->state, [SdiState::Rejected, SdiState::Refused, SdiState::Impossible], true);
        $row->update(['status' => $status->state->value, 'last_error' => $failed ? $status->notice : null]);
        $this->event($row, $status->state->value, (string) $status->notice);
        if ($status->state->refundsQuota()) {
            $this->audit->record('einvoice.rejected', 'app.einvoices', $row->id, ['number' => $row->number]);
        }

        return $row;
    }

    private function event(EInvoice $row, string $kind, string $detail): void
    {
        EInvoiceEvent::create(['einvoice_id' => $row->id, 'kind' => $kind, 'detail' => mb_substr($detail, 0, 2000)]);
    }
}
