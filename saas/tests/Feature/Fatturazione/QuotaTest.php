<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Contracts\EInvoiceUsage;
use App\Modules\Fatturazione\Contracts\IncomingInvoice;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Contracts\SdiState;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEntry;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Sdi\FakeSdiBridge;
use App\Modules\Fatturazione\Services\QuotaExceeded;
use App\Modules\Fatturazione\Services\QuotaService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Carbon\CarbonImmutable;

// Quota di fatture, separazione tra associazioni e ponte finto. Dati inventati.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['einvoice' => ['yearly' => 2]], null);
        }
    });
    app()->forgetInstance(QuotaService::class);
    $this->year = (int) now()->format('Y');
    $this->orgA = $this->createOrg('Circolo Alfa');
    $this->orgB = $this->createOrg('Circolo Beta');
});

/** Una fattura già emessa (con numero e XML), per le prove. */
function issuedInvoice(int $year, int $seq, string $status = 'issued'): EInvoice
{
    return EInvoice::create([
        'year' => $year, 'type' => 'TD01', 'seq' => $seq, 'number' => $seq.'/'.$year, 'issue_date' => $year.'-03-15',
        'status' => $status, 'total_cents' => 12200, 'invoice' => ['x' => 1], 'file_name' => 'IT12345678903_0000'.$seq.'.xml',
        'xml' => '<x/>',
    ]);
}

it('ogni associazione vede solo le proprie fatture, ricevute e movimenti', function (): void {
    $this->orgContext()->run($this->orgA->id, function (): void {
        $inv = issuedInvoice($this->year, 1);
        EInvoiceEvent::create(['einvoice_id' => $inv->id, 'kind' => 'sent', 'detail' => 'ok']);
        app(QuotaService::class)->recordSent($inv);
        expect(EInvoice::query()->count())->toBe(1)->and(EInvoiceEvent::query()->count())->toBe(1)->and(EInvoiceEntry::query()->count())->toBe(1);
    });
    $this->orgContext()->run($this->orgB->id, function (): void {
        expect(EInvoice::query()->count())->toBe(0)->and(EInvoiceEvent::query()->count())->toBe(0)->and(EInvoiceEntry::query()->count())->toBe(0);
        // Lo stesso numero in un'altra associazione è un'altra fattura.
        issuedInvoice($this->year, 1);
        expect(EInvoice::query()->count())->toBe(1);
    });
});

it('la quota è quella del pacchetto più le ricariche, meno le inviate', function (): void {
    $quota = app(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        expect($quota->remaining($this->year))->toBe(2);
        $quota->recordSent(issuedInvoice($this->year, 1));
        expect($quota->remaining($this->year))->toBe(1);
        $quota->addTopup(10);
        expect($quota->remaining($this->year))->toBe(11)->and($quota->topupLeft())->toBe(10);
    });
    // L'altra associazione non è toccata.
    $this->orgContext()->run($this->orgB->id, fn () => expect($quota->remaining($this->year))->toBe(2));
});

it('una fattura inviata due volte consuma una sola unità', function (): void {
    $quota = app(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        $inv = issuedInvoice($this->year, 1);
        $quota->recordSent($inv);
        $quota->recordSent($inv);
        expect($quota->used($this->year))->toBe(1);
    });
});

it('una fattura scartata dallo SDI restituisce la quota', function (): void {
    $quota = app(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        $inv = issuedInvoice($this->year, 1);
        $quota->recordSent($inv);
        expect($quota->remaining($this->year))->toBe(1);
        $inv->update(['status' => 'rejected']);
        expect($quota->remaining($this->year))->toBe(2);
    });
});

it('oltre la quota l\'invio si blocca con un messaggio che invita alla ricarica', function (): void {
    $quota = app(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        $quota->recordSent(issuedInvoice($this->year, 1));
        $quota->recordSent(issuedInvoice($this->year, 2));
        expect($quota->remaining($this->year))->toBe(0);
        expect(fn () => $quota->assertCanSend($this->year))->toThrow(QuotaExceeded::class, 'acquista una ricarica');
        $quota->addTopup(5);
        $quota->assertCanSend($this->year);
    });
});

it('senza il pacchetto non si invia', function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null);
        }
    });
    app()->forgetInstance(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function (): void {
        expect(fn () => app(QuotaService::class)->assertCanSend($this->year))->toThrow(QuotaExceeded::class, 'non è attivo');
    });
});

it('il contatore per il portale conta le inviate dell\'anno, senza le scartate', function (): void {
    $quota = app(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        $quota->recordSent(issuedInvoice($this->year, 1));
        $quota->recordSent(issuedInvoice($this->year, 2, 'rejected'));
    });
    expect(app(EInvoiceUsage::class)->sentThisYear($this->orgA->id))->toBe(1)
        ->and(app(EInvoiceUsage::class)->sentThisYear($this->orgB->id))->toBe(0);
});

it('il ponte finto simula invio, notifiche, rifiuti e fatture passive', function (): void {
    $bridge = app(SdiBridge::class);
    expect($bridge)->toBeInstanceOf(FakeSdiBridge::class);
    $id = $bridge->send($this->orgA->id, 'ref-1', 'IT12345678903_00001.xml', '<x/>');
    expect($bridge->status($this->orgA->id, $id)->state)->toBe(SdiState::Queued);
    $bridge->simulate($id, SdiState::Rejected, '00305: IdFiscaleIVA non valido');
    $st = $bridge->status($this->orgA->id, $id);
    expect($st->state)->toBe(SdiState::Rejected)->and($st->notice)->toContain('00305')
        ->and($st->state->final())->toBeTrue()->and($st->state->refundsQuota())->toBeTrue();
    // Un'altra associazione non vede l'invio.
    expect(fn () => $bridge->status($this->orgB->id, $id))->toThrow(SdiBridgeError::class);
    $bridge->failNext('Ponte non raggiungibile.');
    expect(fn () => $bridge->send($this->orgA->id, 'ref-2', 'a.xml', '<x/>'))->toThrow(SdiBridgeError::class, 'Ponte non raggiungibile.');

    $bridge->receive($this->orgA->id, new IncomingInvoice('p1', 'IT01_1.xml', '<a/>'));
    $bridge->receive($this->orgA->id, new IncomingInvoice('p2', 'IT01_2.xml', '<b/>'));
    expect($bridge->incoming($this->orgA->id, null))->toHaveCount(2)
        ->and($bridge->incoming($this->orgA->id, 'p1'))->toHaveCount(1)
        ->and($bridge->incoming($this->orgB->id, null))->toBe([]);
});

it('le ricariche scadono 12 mesi dopo l\'acquisto e si consumano dalla più vecchia, dopo la quota compresa', function (): void {
    $quota = app(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        $now = CarbonImmutable::now();
        $quota->addTopup(1, $now->subMonths(11)); // scade fra un mese
        $quota->addTopup(5, $now->subMonths(1));  // scade fra undici mesi
        expect($quota->topupLeft())->toBe(6);
        // Due fatture usano la quota compresa (2), la terza prende dalla ricarica più vecchia.
        $quota->recordSent(issuedInvoice($this->year, 1));
        $quota->recordSent(issuedInvoice($this->year, 2));
        expect($quota->remaining($this->year))->toBe(6);
        $quota->recordSent(issuedInvoice($this->year, 3));
        expect($quota->remaining($this->year))->toBe(5)->and($quota->topupLeft())->toBe(5);
    });
    // Fra due mesi la ricarica più vecchia è scaduta (già consumata) e l'altra vale ancora.
    $this->travelTo(CarbonImmutable::now()->addMonths(2));
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        expect($quota->topupLeft())->toBe(5);
    });
    // Fra dodici mesi sono scadute tutte.
    $this->travelTo(CarbonImmutable::now()->addMonths(11));
    $this->orgContext()->run($this->orgA->id, function () use ($quota): void {
        expect($quota->topupLeft())->toBe(0);
    });
    $this->travelBack();
});

it('senza il pacchetto le ricariche restanti non si usano', function (): void {
    $this->orgContext()->run($this->orgA->id, fn () => app(QuotaService::class)->addTopup(10));
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null);
        }
    });
    app()->forgetInstance(QuotaService::class);
    $this->orgContext()->run($this->orgA->id, function (): void {
        expect(app(QuotaService::class)->remaining($this->year))->toBe(0);
        expect(fn () => app(QuotaService::class)->assertCanSend($this->year))->toThrow(QuotaExceeded::class, 'non è attivo');
    });
});
