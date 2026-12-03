<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Fatturazione\Contracts\IncomingInvoice;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Models\EInvoiceDigest;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Services\DigestService;
use App\Modules\Fatturazione\Services\InboxService;
use Illuminate\Database\QueryException;

// Registro delle impronte: solo in aggiunta, ogni file una volta, e si vede se un file cambia.
beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $bridge = app(SdiBridge::class);
    $bridge->receive($this->alfa->id, new IncomingInvoice('p-001', 'IT01234567897_AAAAA.xml', passiveXml()));
    $bridge->receive($this->alfa->id, new IncomingInvoice('p-002', 'IT01234567897_AAAAB.xml', 'non-e-xml'));
    $this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch());
});

it('registra l\'impronta di ogni file una volta sola', function (): void {
    $run = fn (callable $f) => $this->orgContext()->run($this->alfa->id, $f);

    expect($run(fn () => app(DigestService::class)->capture()))->toBe(2)
        ->and($run(fn () => app(DigestService::class)->capture()))->toBe(0)
        ->and($run(fn () => app(DigestService::class)->mismatches()))->toBe([]);
    $digest = $run(fn () => EInvoiceDigest::query()->where('source', 'received')->orderBy('name')->first());
    expect($digest?->sha256)->toBe(hash('sha256', passiveXml()));
});

it('si accorge di un file cambiato dopo la registrazione', function (): void {
    $run = fn (callable $f) => $this->orgContext()->run($this->alfa->id, $f);
    $run(fn () => app(DigestService::class)->capture());

    $run(fn () => EInvoiceInbox::query()->where('bridge_id', 'p-001')->update(['xml' => passiveXml().'<!-- toccato -->']));

    expect($run(fn () => app(DigestService::class)->mismatches()))->toBe([['source' => 'received', 'name' => 'IT01234567897_AAAAA.xml']]);
});

it('il registro non si modifica né si cancella', function (): void {
    $run = fn (callable $f) => $this->orgContext()->run($this->alfa->id, $f);
    $run(fn () => app(DigestService::class)->capture());

    expect(fn () => $run(fn () => EInvoiceDigest::query()->update(['sha256' => str_repeat('0', 64)])))->toThrow(QueryException::class);
});

it('il comando registra le impronte per chi ha la fattura elettronica accesa', function (): void {
    $this->artisan('saas:einvoice:digest')->assertSuccessful();
    // Funzione spenta di partenza: nessuna impronta.
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoiceDigest::query()->count()))->toBe(0);
});
