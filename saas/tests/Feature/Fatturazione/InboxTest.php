<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Features;
use App\Modules\Fatturazione\Contracts\IncomingInvoice;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Services\InboxService;

// Fatture ricevute inventate, dal ponte finto.
beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->bridge = app(SdiBridge::class);
});

it('scarica le passive una volta sola e riprende dall\'ultima, anche senza pacchetto', function (): void {
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-001', 'IT01234567897_AAAAA.xml', passiveXml(), '2027-03-16T09:00:00+00:00'));
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-002', 'IT01234567897_AAAAB.xml', 'non-e-xml'));

    $new = $this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch());
    expect($new)->toBe(2);
    $rows = $this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->orderBy('bridge_id')->get());
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->number)->toBe('FT/77')->and($rows[0]->total_cents)->toBe(12200)->and($rows[0]->status)->toBe('new')
        ->and($rows[1]->parse_error)->not->toBeNull();

    // Un secondo giro non riscarica; una nuova arrivata sì.
    expect($this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch()))->toBe(0);
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-003', 'IT01234567897_AAAAC.xml', passiveXml()));
    expect($this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch()))->toBe(1);
});

it('le passive di un\'associazione non finiscono in un\'altra', function (): void {
    $beta = $this->createOrg('Circolo Beta');
    $this->bridge->receive($beta->id, new IncomingInvoice('p-100', 'IT01234567897_BBBBB.xml', passiveXml()));

    expect($this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch()))->toBe(0);
    expect($this->orgContext()->run($beta->id, fn () => app(InboxService::class)->fetch()))->toBe(1);
});

it('il comando scarica solo per chi ha la funzione accesa', function (): void {
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-200', 'IT01234567897_CCCCC.xml', passiveXml()));

    $this->artisan('saas:einvoice:fetch')->assertExitCode(0);
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->count()))->toBe(0);

    config(['saas.einvoice.enabled' => true]);
    app()->forgetScopedInstances();
    app()->forgetInstance(Features::class);
    $this->artisan('saas:einvoice:fetch')->assertExitCode(0);
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->count()))->toBe(1);
});
