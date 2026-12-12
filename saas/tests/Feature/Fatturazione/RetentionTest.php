<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Retention\EInvoiceFilesRetention;
use App\Modules\Fatturazione\Services\DigestService;
use App\Modules\Fatturazione\Services\EInvoiceService;

// File XML a fine conservazione: si toglie solo il contenuto, la riga resta con la traccia. Dati inventati.
beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
});

function retIssued(int $seq, string $date): EInvoice
{
    return EInvoice::create([
        'year' => (int) substr($date, 0, 4), 'type' => 'TD01', 'seq' => $seq, 'number' => $seq.'/'.substr($date, 0, 4), 'issue_date' => $date,
        'status' => 'accepted', 'total_cents' => 1000, 'invoice' => [], 'file_name' => "F{$seq}.xml", 'xml' => '<x/>',
    ]);
}

it('elenca i file con data e dimensione e li toglie lasciando la riga e la traccia', function (): void {
    $out = $this->orgContext()->run($this->alfa->id, function () {
        $r = app(EInvoiceFilesRetention::class);
        $issued = retIssued(1, '2027-03-01');
        $inbox = EInvoiceInbox::create(['bridge_id' => 'p1', 'file_name' => 'a.xml', 'xml' => '<passiva/>', 'issue_date' => '2027-01-05']);
        $docs = iterator_to_array($r->documents(), false);
        $ids = array_map(static fn ($d): string => $d->id, $docs);
        $done = $r->forget($ids);
        $again = $r->forget($ids);

        return [$ids, $docs[0]->date->toDateString(), $docs[0]->bytes, $done, $again, $issuedRow = EInvoice::query()->find($issued->id), $inboxRow = EInvoiceInbox::query()->find($inbox->id), iterator_to_array($r->documents(), false), [$issuedRow?->xml, $issuedRow?->file_expired_at !== null, $issuedRow?->number, $inboxRow?->xml, $inboxRow?->file_expired_at !== null, $inboxRow?->supplier_name]];
    });

    expect($out[0])->toHaveCount(2)->and($out[0][0])->toStartWith('emessa:')->and($out[0][1])->toStartWith('ricevuta:')
        ->and($out[1])->toBe('2027-03-01')->and($out[2])->toBe(4)->and($out[3])->toBe(2)->and($out[4])->toBe(0)
        ->and($out[8])->toBe([null, true, '1/2027', null, true, null])
        ->and($out[7])->toBe([]);
});

it('è registrato per la fine conservazione, il registro delle impronte salta i file tolti e le pagine non offrono il download', function (): void {
    expect(array_map(static fn (object $o): string => $o::class, iterator_to_array(app()->tagged(DocumentRetention::TAG), false)))->toContain(EInvoiceFilesRetention::class);
    $count = $this->orgContext()->run($this->alfa->id, function () {
        retIssued(1, '2027-03-01');
        EInvoiceInbox::create(['bridge_id' => 'p1', 'file_name' => 'a.xml', 'xml' => '<passiva/>']);
        app(EInvoiceFilesRetention::class)->forget(array_map(static fn ($d): string => $d->id, iterator_to_array(app(EInvoiceFilesRetention::class)->documents(), false)));

        return app(DigestService::class)->capture();
    });

    expect($count)->toBe(0);
});

it('dopo la cancellazione del file la pagina lo dice e la fattura non si invia più', function (): void {
    $id = $this->orgContext()->run($this->alfa->id, function () {
        $row = EInvoice::create(['year' => 2027, 'type' => 'TD01', 'seq' => 1, 'number' => '1/2027', 'issue_date' => '2027-03-01', 'status' => 'issued', 'total_cents' => 1000, 'invoice' => [], 'file_name' => 'F1.xml', 'xml' => '<x/>']);
        app(EInvoiceFilesRetention::class)->forget(['emessa:'.$row->id]);

        return $row->id;
    });

    $this->orgContext()->run($this->alfa->id, function () use ($id): void {
        expect(fn () => app(EInvoiceService::class)->send($id))->toThrow(RuntimeException::class, 'fine conservazione');
    });
});
