<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Contracts\SdiState;
use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\InvoiceCodec;
use App\Modules\Fatturazione\Data\InvoiceLine;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Data\Payment;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Sdi\FakeSdiBridge;
use App\Modules\Fatturazione\Services\EInvoiceService;
use App\Modules\Fatturazione\Services\InvoiceInvalid;
use App\Modules\Fatturazione\Services\QuotaExceeded;
use App\Modules\Fatturazione\Services\QuotaService;
use App\Modules\Fatturazione\Xml\SchemaValidator;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;

// Emissione, invio e notifiche di una fattura con il ponte finto. Dati inventati, nessun invio reale.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['einvoice' => ['yearly' => 2]], null);
        }
    });
    app()->forgetInstance(QuotaService::class);
    $this->org = $this->createOrg('Circolo Gamma');
    $this->year = (int) now('Europe/Rome')->format('Y');
});

function svcInvoice(string $date, string $type = 'TD01', int $price = 50000): Invoice
{
    return new Invoice(
        type: $type, number: '', date: $date,
        seller: new Party('Associazione Esempio APS', null, null, '12345678903', '12345678903', 'Via Roma', '10', '00184', 'Roma', 'RM'),
        sellerRegime: 'RF01',
        buyer: new Party('Ditta Rossi S.r.l.', null, null, '01234567897', '01234567897', 'Via Milano', null, '20121', 'Milano', 'MI'),
        recipientCode: '0000000', recipientPec: null,
        lines: [new InvoiceLine('Pubblicità sul sito', 1000, $price, 22)],
        payment: new Payment('MP05', 'IT60X0542811101000000123456', null),
        relatedNumber: $type === 'TD04' ? '1/2026' : null,
        relatedDate: $type === 'TD04' ? '2026-12-20' : null,
    );
}

it('emette numerando per associazione, anno e tipo, con XML valido e file dal nome SDI', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(EInvoiceService::class);
        $date = $this->year.'-03-15';
        $a = $svc->issue($svc->createDraft(svcInvoice($date))->id);
        $b = $svc->issue($svc->createDraft(svcInvoice($date))->id);
        $nc = $svc->issue($svc->createDraft(svcInvoice($date, 'TD04'))->id);
        $old = $svc->issue($svc->createDraft(svcInvoice(($this->year - 1).'-12-20'))->id);

        expect($a->number)->toBe('1/'.$this->year)->and($a->status)->toBe('issued')->and($a->total_cents)->toBe(61000)
            ->and($b->number)->toBe('2/'.$this->year)
            ->and($nc->number)->toBe('NC1/'.$this->year)
            ->and($old->number)->toBe('1/'.($this->year - 1))
            ->and($a->file_name)->toBe('IT12345678903_00001.xml')->and($b->file_name)->toBe('IT12345678903_00002.xml')
            ->and(SchemaValidator::validate((string) $a->xml))->toBe([])
            ->and($a->xml)->toContain('<Numero>1/'.$this->year.'</Numero>');
        // La fotografia dei dati torna uguale (numero compreso).
        expect(InvoiceCodec::fromArray($a->invoice)->number)->toBe('1/'.$this->year);
    });
});

it('non emette una fattura con errori formali e non la emette due volte', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(EInvoiceService::class);
        $bad = $svc->createDraft(svcInvoice($this->year.'-03-15', 'TD04'));
        // Nota di credito senza riferimento alla fattura che corregge.
        $data = $bad->invoice;
        $data['related_number'] = null;
        $bad->update(['invoice' => $data]);
        try {
            $svc->issue($bad->id);
            $this->fail('doveva rifiutare');
        } catch (InvoiceInvalid $e) {
            expect($e->errors)->toContain('La nota di credito deve indicare numero e data della fattura che corregge.');
        }
        expect(EInvoice::query()->findOrFail($bad->id)->status)->toBe('draft');

        $ok = $svc->issue($svc->createDraft(svcInvoice($this->year.'-03-15'))->id);
        expect(fn () => $svc->issue($ok->id))->toThrow(RuntimeException::class, 'già stata emessa');
    });
});

it('invia al ponte, consuma la quota e segue le notifiche dello SDI', function (): void {
    $bridge = app(SdiBridge::class);
    expect($bridge)->toBeInstanceOf(FakeSdiBridge::class);
    $this->orgContext()->run($this->org->id, function () use ($bridge): void {
        $svc = app(EInvoiceService::class);
        $quota = app(QuotaService::class);
        $inv = $svc->issue($svc->createDraft(svcInvoice($this->year.'-03-15'))->id);
        expect(fn () => $svc->send($svc->createDraft(svcInvoice($this->year.'-03-16'))->id))->toThrow(RuntimeException::class, 'Prima emetti');

        $sent = $svc->send($inv->id);
        expect($sent->status)->toBe('queued')->and($sent->bridge_id)->not->toBeNull()
            ->and($bridge->xmlOf((string) $sent->bridge_id))->toBe($inv->xml)
            ->and($quota->remaining($this->year))->toBe(1);
        expect(fn () => $svc->send($inv->id))->toThrow(RuntimeException::class, 'già stata inviata');

        $bridge->simulate((string) $sent->bridge_id, SdiState::Delivered);
        expect($svc->refresh($inv->id)->status)->toBe('delivered');
        $bridge->simulate((string) $sent->bridge_id, SdiState::Accepted);
        expect($svc->refresh($inv->id)->status)->toBe('accepted')
            ->and($svc->refresh($inv->id)->status)->toBe('accepted'); // definitiva: non richiede più il ponte
        expect(EInvoiceEvent::query()->where('einvoice_id', $inv->id)->pluck('kind')->all())
            ->toEqualCanonicalizing(['issued', 'queued', 'delivered', 'accepted']);
    });
});

it('una fattura scartata dallo SDI mostra il motivo e restituisce la quota', function (): void {
    $bridge = app(SdiBridge::class);
    $this->orgContext()->run($this->org->id, function () use ($bridge): void {
        $svc = app(EInvoiceService::class);
        $quota = app(QuotaService::class);
        $inv = $svc->send($svc->issue($svc->createDraft(svcInvoice($this->year.'-03-15'))->id)->id);
        expect($quota->remaining($this->year))->toBe(1);
        $bridge->simulate((string) $inv->bridge_id, SdiState::Rejected, '00305: IdFiscaleIVA del cessionario non valido');
        $r = $svc->refresh($inv->id);
        expect($r->status)->toBe('rejected')->and($r->last_error)->toContain('00305')->and($quota->remaining($this->year))->toBe(2);
    });
});

it('se il ponte non risponde la fattura resta emessa, la quota intatta, e si può riprovare', function (): void {
    $bridge = app(SdiBridge::class);
    $this->orgContext()->run($this->org->id, function () use ($bridge): void {
        $svc = app(EInvoiceService::class);
        $inv = $svc->issue($svc->createDraft(svcInvoice($this->year.'-03-15'))->id);
        $bridge->failNext('Il servizio non è raggiungibile, riprova tra poco.', 'fornitore_non_disponibile', true);
        expect(fn () => $svc->send($inv->id))->toThrow(SdiBridgeError::class, 'non è raggiungibile');
        $row = EInvoice::query()->findOrFail($inv->id);
        expect($row->status)->toBe('issued')->and($row->last_error)->toContain('non è raggiungibile')
            ->and(app(QuotaService::class)->remaining($this->year))->toBe(2);
        expect($svc->send($inv->id)->status)->toBe('queued');
    });
});

it('oltre la quota l\'invio si blocca con l\'invito alla ricarica, e con la ricarica riparte', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(EInvoiceService::class);
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $svc->issue($svc->createDraft(svcInvoice($this->year.'-03-1'.$i))->id)->id;
        }
        $svc->send($ids[0]);
        $svc->send($ids[1]);
        expect(fn () => $svc->send($ids[2]))->toThrow(QuotaExceeded::class, 'ricarica');
        expect(EInvoice::query()->findOrFail($ids[2])->status)->toBe('issued');
        app(QuotaService::class)->addTopup($this->year, 5);
        expect($svc->send($ids[2])->status)->toBe('queued');
    });
});
