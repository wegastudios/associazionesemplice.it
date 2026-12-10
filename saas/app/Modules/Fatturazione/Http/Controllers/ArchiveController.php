<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Http\Controllers;

use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Rules\Amounts;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Archivio documenti: le fatture emesse e ricevute in sola lettura, con il file XML di ciascuna, anche con la fattura elettronica
 * spenta. Non si crea, non si invia e non si cambia niente da qui; l'esportazione completa è la pagina di sempre.
 */
final readonly class ArchiveController
{
    public function index(): Response
    {
        return Inertia::render('Fatturazione/Archivio', [
            'issued' => EInvoice::query()->whereNotNull('seq')->orderByDesc('issue_date')->orderByDesc('seq')->limit(500)->get()
                ->map(static fn (EInvoice $i): array => [
                    'id' => $i->id, 'number' => $i->number, 'issue_date' => $i->issue_date, 'type' => $i->type === 'TD04' ? 'Nota di credito' : 'Fattura',
                    'total' => Amounts::format($i->total_cents), 'status' => $i->status, 'has_xml' => $i->xml !== null,
                ])->values()->all(),
            'received' => EInvoiceInbox::query()->orderByDesc('created_at')->limit(500)->get()
                ->map(static fn (EInvoiceInbox $i): array => [
                    'id' => $i->id, 'number' => $i->number, 'issue_date' => $i->issue_date, 'supplier' => $i->supplier_name,
                    'total' => $i->total_cents === null ? null : Amounts::format($i->total_cents), 'has_xml' => $i->xml !== null,
                ])->values()->all(),
        ]);
    }

    public function issuedXml(string $invoice): HttpResponse
    {
        $row = EInvoice::query()->whereNotNull('seq')->whereNotNull('xml')->findOrFail($invoice);

        return $this->download((string) $row->xml, (string) ($row->file_name ?? 'fattura.xml'));
    }

    public function receivedXml(string $item): HttpResponse
    {
        $row = EInvoiceInbox::query()->whereNotNull('xml')->findOrFail($item);

        return $this->download((string) $row->xml, $row->file_name);
    }

    private function download(string $xml, string $fileName): HttpResponse
    {
        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName).'"',
        ]);
    }
}
