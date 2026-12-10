<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceDigest;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use Generator;

/**
 * Registro delle impronte di XML emessi, XML ricevuti e ricevute SDI (strada A dell’Archivio documenti: la conservazione
 * a norma la fa il servizio dell'Agenzia delle Entrate, noi teniamo la prova che i file non sono cambiati).
 * `capture` registra le impronte mancanti (si può rilanciare quando si vuole), `verify` ricalcola e confronta.
 */
final class DigestService
{
    /** Registra le impronte dei file che ancora non ne hanno; restituisce quante nuove. */
    public function capture(): int
    {
        $known = [];
        foreach (EInvoiceDigest::query()->get(['source', 'ref_id']) as $d) {
            $known[$d->source.':'.$d->ref_id] = true;
        }
        $new = 0;
        foreach ($this->files() as [$source, $id, $name, $content]) {
            if (isset($known[$source.':'.$id])) {
                continue;
            }
            EInvoiceDigest::query()->create(['source' => $source, 'ref_id' => $id, 'name' => $name, 'sha256' => hash('sha256', $content), 'captured_at' => now()]);
            $new++;
        }

        return $new;
    }

    /**
     * File il cui contenuto di oggi non corrisponde all'impronta registrata.
     *
     * @return list<array{source: string, name: string}>
     */
    public function mismatches(): array
    {
        $now = [];
        foreach ($this->files() as [$source, $id, , $content]) {
            $now[$source.':'.$id] = hash('sha256', $content);
        }
        $bad = [];
        foreach (EInvoiceDigest::query()->get() as $d) {
            if (($now[$d->source.':'.$d->ref_id] ?? null) !== $d->sha256) {
                $bad[] = ['source' => $d->source, 'name' => $d->name];
            }
        }

        return $bad;
    }

    /**
     * @return Generator<int, array{0: string, 1: string, 2: string, 3: string}> origine, id, nome, contenuto
     */
    private function files(): Generator
    {
        foreach (EInvoice::query()->whereNotNull('seq')->whereNotNull('xml')->orderBy('created_at')->get() as $i) {
            yield ['issued', $i->id, (string) ($i->file_name ?? $i->number), (string) $i->xml];
            foreach (EInvoiceEvent::query()->where('einvoice_id', $i->id)->orderBy('created_at')->get() as $e) {
                yield ['receipt', $e->id, $i->number.' '.$e->kind, $e->kind."\n".$e->created_at->toIso8601String()."\n".$e->detail];
            }
        }
        foreach (EInvoiceInbox::query()->whereNotNull('xml')->orderBy('created_at')->get() as $r) {
            yield ['received', $r->id, $r->file_name, (string) $r->xml];
        }
    }
}
