<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Inertia\Testing\AssertableInertia as Assert;

// Archivio documenti: le fatture in sola lettura anche con la fattura elettronica spenta (senza il pacchetto einvoice). Dati inventati.
beforeEach(function (): void {
    config(['saas.einvoice.enabled' => true, 'saas.einvoice_archive.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
});

/** @param  array<string, mixed>  $packages */
function arcRights(array $packages): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($packages) implements Entitlements
    {
        /** @param  array<string, mixed>  $packages */
        public function __construct(private array $packages) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, $this->packages, null, null, 'media');
        }
    });
}

it('con il solo Archivio mostra emesse e ricevute e dà gli XML, mentre le pagine della fattura sono chiuse', function (): void {
    config(['saas.einvoice.enabled' => false]); // l'Archivio non dipende nemmeno dall'interruttore della fattura elettronica
    arcRights(['einvoice_archive' => []]);
    [$issued, $received] = $this->orgContext()->run($this->alfa->id, fn () => [
        EInvoice::create([
            'year' => 2027, 'type' => 'TD01', 'seq' => 1, 'number' => '1/2027', 'issue_date' => '2027-03-15', 'status' => 'accepted', 'total_cents' => 12200,
            'invoice' => [], 'file_name' => 'IT12345678903_00001.xml', 'xml' => '<emessa/>',
        ]),
        EInvoiceInbox::create(['bridge_id' => 'p1', 'file_name' => 'IT01234567897_AAAAA.xml', 'xml' => '<ricevuta/>', 'number' => 'FT/77', 'supplier_name' => 'Fornitore Beta']),
    ]);

    $this->actingAs($this->anna)->get('/gestionale/fatture-archivio')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Fatturazione/Archivio')
            ->where('issued.0.number', '1/2027')->where('received.0.supplier', 'Fornitore Beta'));
    $this->actingAs($this->anna)->get("/gestionale/fatture-archivio/emesse/{$issued->id}/xml")->assertOk()->assertSee('<emessa/>', false);
    $this->actingAs($this->anna)->get("/gestionale/fatture-archivio/ricevute/{$received->id}/xml")->assertOk()->assertSee('<ricevuta/>', false);
    $this->actingAs($this->anna)->get('/gestionale/fatture')->assertNotFound();
});

it('senza il pacchetto Archivio la pagina non c\'è', function (): void {
    arcRights(['einvoice' => ['yearly' => 50]]);

    $this->actingAs($this->anna)->get('/gestionale/fatture-archivio')->assertNotFound();
});
