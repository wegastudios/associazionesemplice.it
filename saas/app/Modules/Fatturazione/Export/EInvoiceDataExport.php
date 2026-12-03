<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Export;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Rules\Amounts;

/**
 * Le fatture elettroniche nell'esportazione completa: gli XML emessi e ricevuti così come sono (sono i documenti da
 * conservare), l'elenco di ciascun gruppo e le ricevute dello SDI di ogni fattura emessa. I file ci sono anche con
 * l'interruttore spento, se ci sono dati: chi ha emesso o ricevuto fatture deve poterle sempre portare via.
 */
final readonly class EInvoiceDataExport implements DataExport
{
    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting)) {
            return [];
        }
        $files = [];
        $names = [];

        $issued = [];
        $receipts = [];
        foreach (EInvoice::query()->whereNotNull('seq')->orderBy('year')->orderBy('type')->orderBy('seq')->get() as $i) {
            $issued[] = [
                (string) $i->number, $i->type === 'TD04' ? 'Nota di credito' : 'Fattura', $i->issue_date, $this->buyer($i), Amounts::format($i->total_cents),
                $i->status, (string) $i->file_name, $i->ledger_ids === null ? 'No' : 'Sì',
            ];
            if ($i->xml !== null) {
                $files['fatture-elettroniche/emesse/'.$this->unique($names, 'emesse', (string) ($i->file_name ?? 'fattura.xml'))] = $i->xml;
            }
            foreach (EInvoiceEvent::query()->where('einvoice_id', $i->id)->orderBy('created_at')->get() as $e) {
                $receipts[] = [(string) $i->number, $e->created_at->toIso8601String(), $e->kind, $e->detail];
            }
        }
        if ($issued !== []) {
            $files['fatture-elettroniche/elenco-emesse.csv'] = Csv::build(['Numero', 'Tipo', 'Data', 'Cliente', 'Totale', 'Stato', 'File', 'In prima nota'], $issued);
            $files['fatture-elettroniche/ricevute-sdi.csv'] = Csv::build(['Fattura', 'Data e ora', 'Passaggio', 'Dettaglio'], $receipts);
        }

        $received = [];
        foreach (EInvoiceInbox::query()->orderBy('created_at')->get() as $r) {
            $received[] = [
                (string) $r->number, (string) $r->doc_type, (string) $r->issue_date, (string) $r->supplier_name, (string) $r->supplier_vat,
                $r->total_cents === null ? '' : Amounts::format($r->total_cents), $r->status, $r->file_name,
            ];
            $files['fatture-elettroniche/ricevute/'.$this->unique($names, 'ricevute', $r->file_name)] = $r->xml;
        }
        if ($received !== []) {
            $files['fatture-elettroniche/elenco-ricevute.csv'] = Csv::build(['Numero', 'Tipo', 'Data', 'Fornitore', 'Partita IVA', 'Totale', 'Stato', 'File'], $received);
        }

        return $files;
    }

    /**
     * Un nome di file non ripetuto dentro la cartella, senza caratteri strani.
     *
     * @param  array<string, array<string, true>>  $names  i nomi già dati, per cartella
     */
    private function unique(array &$names, string $folder, string $fileName): string
    {
        $base = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        $name = $base;
        for ($n = 2; isset($names[$folder][$name]); $n++) {
            $name = $n.'-'.$base;
        }
        $names[$folder][$name] = true;

        return $name;
    }

    private function buyer(EInvoice $i): string
    {
        $buyer = $i->invoice['buyer'] ?? null;
        if (! is_array($buyer)) {
            return '';
        }
        $parts = [];
        foreach (['name', 'first_name', 'last_name'] as $key) {
            $v = $buyer[$key] ?? null;
            if (is_string($v) && $v !== '') {
                $parts[] = $v;
            }
        }

        return implode(' ', $parts);
    }
}
