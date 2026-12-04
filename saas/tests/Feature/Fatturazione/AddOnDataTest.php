<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Services\EInvoiceAddOnData;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Dati della fattura elettronica a pacchetto tolto: bozze sempre, il resto no con l'Archivio di legge (10 anni). Dati inventati.
beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
});

/** @param  array<string, mixed>  $packages */
function edRights(array $packages): void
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

function edInvoice(?int $seq, string $date, ?string $related = null): EInvoice
{
    return EInvoice::create([
        'year' => (int) substr($date, 0, 4), 'type' => $related === null ? 'TD01' : 'TD04', 'seq' => $seq, 'number' => $seq === null ? null : $seq.'/'.substr($date, 0, 4),
        'issue_date' => $date, 'status' => $seq === null ? 'draft' : 'accepted', 'total_cents' => 1000, 'invoice' => [], 'file_name' => $seq === null ? null : "F{$seq}.xml",
        'xml' => $seq === null ? null : '<x/>', 'related_id' => $related,
    ]);
}

function edData(): AddOnData
{
    return app(EInvoiceAddOnData::class);
}

it('senza l\'Archivio cancella bozze, emesse, ricevute e passaggi', function (): void {
    edRights(['einvoice' => ['yearly' => 50]]);
    $left = $this->orgContext()->run($this->alfa->id, function () {
        $old = edInvoice(1, '2027-03-01');
        edInvoice(null, '2027-03-01');
        $recent = edInvoice(2, '2027-03-02');
        EInvoiceEvent::create(['einvoice_id' => $old->id, 'kind' => 'accepted', 'detail' => 'ok']);
        EInvoiceEvent::create(['einvoice_id' => $recent->id, 'kind' => 'accepted', 'detail' => 'ok']);
        EInvoiceInbox::create(['bridge_id' => 'p1', 'file_name' => 'a.xml', 'xml' => '<x/>', 'issue_date' => '2027-01-01']);
        expect(edData()->feature())->toBe(Feature::EInvoice)->and(edData()->count())->toBe(4);
        edData()->purge();

        return [EInvoice::query()->count(), EInvoiceEvent::query()->count(), EInvoiceInbox::query()->count()];
    });

    expect($left)->toBe([0, 0, 0]);
});

it('con l\'Archivio di legge tiene tutto ciò che ha meno di 10 anni e cancella le bozze e il più vecchio', function (): void {
    edRights(['einvoice' => ['yearly' => 50], 'einvoice_archive' => []]);
    $this->travelTo(CarbonImmutable::parse('2038-06-01')); // le fatture dal 2027: dieci anni dopo le prime sono vecchie
    $left = $this->orgContext()->run($this->alfa->id, function () {
        $old = edInvoice(1, '2027-03-01');
        edInvoice(null, '2027-03-01');
        $recent = edInvoice(2, '2036-03-01');
        EInvoiceEvent::create(['einvoice_id' => $old->id, 'kind' => 'accepted', 'detail' => 'ok']);
        EInvoiceEvent::create(['einvoice_id' => $recent->id, 'kind' => 'accepted', 'detail' => 'ok']);
        EInvoiceInbox::create(['bridge_id' => 'p-old', 'file_name' => 'old.xml', 'xml' => '<x/>', 'issue_date' => '2027-01-01']);
        EInvoiceInbox::create(['bridge_id' => 'p-new', 'file_name' => 'new.xml', 'xml' => '<x/>', 'issue_date' => '2037-03-01']);
        edData()->purge();

        return [EInvoice::query()->pluck('number')->all(), EInvoiceEvent::query()->count(), EInvoiceInbox::query()->pluck('bridge_id')->all()];
    });

    expect($left[0])->toHaveCount(1)->and($left[1])->toBe(1)->and($left[2])->toBe(['p-new']);
});

it('una fattura richiamata da una nota di credito che resta non si cancella', function (): void {
    edRights(['einvoice' => ['yearly' => 50], 'einvoice_archive' => []]);
    $this->travelTo(CarbonImmutable::parse('2038-06-01')); // le fatture dal 2027: dieci anni dopo le prime sono vecchie
    $left = $this->orgContext()->run($this->alfa->id, function () {
        $old = edInvoice(1, '2027-03-01');
        edInvoice(2, '2037-03-01', $old->id);
        edData()->purge();

        return EInvoice::query()->count();
    });

    expect($left)->toBe(2);
});

it('è registrato per il ritiro e non tocca la prima nota', function (): void {
    expect(array_map(static fn (object $o): string => $o::class, iterator_to_array(app()->tagged(AddOnData::TAG), false)))->toContain(EInvoiceAddOnData::class);
    expect(DB::table('information_schema.tables')->where('table_name', 'einvoice_digests')->exists())->toBeTrue();
});
