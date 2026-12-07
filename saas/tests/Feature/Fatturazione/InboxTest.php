<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Fatturazione\Contracts\IncomingInvoice;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Services\InboxService;
use Inertia\Testing\AssertableInertia as Assert;

// Fatture ricevute inventate, dal ponte finto.
beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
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

// Pagine delle fatture ricevute.
function inboxPages(object $test): array
{
    config(['saas.einvoice.enabled' => true]);
    einvPackages([$test->alfa->id]);

    return [$test->anna];
}

it('mostra l\'elenco, e finché non c\'è il codice destinatario dice che la ricezione non è attiva', function (): void {
    [$anna] = inboxPages($this);
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-300', 'IT01234567897_DDDDD.xml', passiveXml()));
    $this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch());

    $this->actingAs($anna)->get('/gestionale/fatture-ricevute')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Fatturazione/Ricevute')->where('active', false)->has('items', 1)->where('items.0.supplier', 'Fornitore Uno S.r.l.')->where('items.0.total', '122.00'));

    config(['saas.einvoice.destination_code' => 'ABC1234']);
    $this->actingAs($anna)->get('/gestionale/fatture-ricevute')->assertInertia(fn (Assert $page) => $page->where('active', true)->where('destinationCode', 'ABC1234'));
});

it('registra la fattura ricevuta come spesa, la toglie, la mette da parte, e scarica l\'XML', function (): void {
    [$anna] = inboxPages($this);
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-301', 'IT01234567897_EEEEE.xml', passiveXml()));
    $this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch());
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->sole());
    $account = $this->orgContext()->run($this->alfa->id, fn () => app(App\Modules\Contabilita\Contracts\Ledger::class)->openAccounts()[0]['id']);
    $form = ['account_id' => $account, 'date' => now('Europe/Rome')->toDateString(), 'kind' => 'general'];

    $this->actingAs($anna)->get("/gestionale/fatture-ricevute/{$row->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Fatturazione/RicevutaDettaglio')->where('item.status', 'new')->where('warning', null));
    $this->actingAs($anna)->get("/gestionale/fatture-ricevute/{$row->id}/xml")->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$row->id}/prima-nota", $form)->assertSessionHasNoErrors();
    $reg = $this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->sole());
    expect($reg->status)->toBe('registered')->and($reg->ledger_id)->not->toBeNull();
    expect($this->orgContext()->run($this->alfa->id, fn () => app(App\Modules\Contabilita\Contracts\Ledger::class)->liveAmounts([$reg->ledger_id])))->toBe([$reg->ledger_id => 12200]);

    // Due volte no; da parte nemmeno finché è in prima nota.
    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$row->id}/prima-nota", $form)->assertSessionHasErrors('inbox');
    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$row->id}/metti-da-parte")->assertSessionHasErrors('inbox');

    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$row->id}/prima-nota/togli")->assertSessionHasNoErrors();
    $back = $this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->sole());
    expect($back->status)->toBe('new')->and($back->ledger_id)->toBeNull();
    expect($this->orgContext()->run($this->alfa->id, fn () => app(App\Modules\Contabilita\Contracts\Ledger::class)->liveAmounts([$reg->ledger_id])))->toBe([]);

    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$row->id}/metti-da-parte")->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->sole()->status))->toBe('ignored');
    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$row->id}/ripristina")->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->sole()->status))->toBe('new');
});

it('una nota di credito ricevuta e un file che non si legge non si registrano da qui, e «Controlla ora» scarica', function (): void {
    [$anna] = inboxPages($this);
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-400', 'IT01234567897_FFFFF.xml', str_replace('TD01', 'TD04', passiveXml())));
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-401', 'IT01234567897_GGGGG.xml.p7m', 'non-e-xml'));
    $this->actingAs($anna)->post('/gestionale/fatture-ricevute/scarica')->assertSessionHasNoErrors();
    $rows = $this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->orderBy('bridge_id')->get());
    expect($rows)->toHaveCount(2);
    $account = $this->orgContext()->run($this->alfa->id, fn () => app(App\Modules\Contabilita\Contracts\Ledger::class)->openAccounts()[0]['id']);
    $form = ['account_id' => $account, 'date' => now('Europe/Rome')->toDateString(), 'kind' => 'general'];

    $this->actingAs($anna)->get("/gestionale/fatture-ricevute/{$rows[0]->id}")->assertInertia(fn (Assert $page) => $page->whereNot('warning', null));
    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$rows[0]->id}/prima-nota", $form)->assertSessionHasErrors('inbox');
    $this->actingAs($anna)->post("/gestionale/fatture-ricevute/{$rows[1]->id}/prima-nota", $form)->assertSessionHasErrors('inbox');
});

it('un\'altra associazione non vede le fatture ricevute e senza pacchetto le pagine non esistono', function (): void {
    [$anna] = inboxPages($this);
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-500', 'IT01234567897_HHHHH.xml', passiveXml()));
    $this->orgContext()->run($this->alfa->id, fn () => app(InboxService::class)->fetch());
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoiceInbox::query()->sole());
    $beta = $this->createOrg('Circolo Beta');
    $bea = $this->createUser('bea@example.com', twoFactor: true);
    $this->addOperator($beta, $bea, OrgRole::Owner);
    einvPackages([$this->alfa->id, $beta->id]);
    $this->actingAs($bea)->get("/gestionale/fatture-ricevute/{$row->id}")->assertNotFound();

    einvPackages([]);
    $this->actingAs($anna)->get('/gestionale/fatture-ricevute')->assertNotFound();
});

// Conservazione: le fatture nell'esportazione completa.
it('l\'esportazione completa porta gli XML emessi e ricevuti, gli elenchi e le ricevute dello SDI, anche a funzione spenta', function (): void {
    $this->bridge->receive($this->alfa->id, new IncomingInvoice('p-600', 'IT01234567897_IIIII.xml', passiveXml()));
    // Funzione davvero spenta: né interruttore né pacchetto, e l'esportazione c'è lo stesso.
    expect(app(Features::class)->enabled(App\Modules\Core\Contracts\Feature::EInvoice, $this->alfa->id))->toBeFalse();
    $files = $this->orgContext()->run($this->alfa->id, function () {
        $note = App\Modules\Fatturazione\Models\EInvoice::create([
            'year' => 2027, 'type' => 'TD01', 'seq' => 1, 'number' => '1/2027', 'issue_date' => '2027-03-15', 'status' => 'accepted', 'total_cents' => 12200,
            'invoice' => ['buyer' => ['name' => 'Ditta Rossi S.r.l.']], 'file_name' => 'IT12345678903_00001.xml', 'xml' => '<x/>',
        ]);
        App\Modules\Fatturazione\Models\EInvoiceEvent::create(['einvoice_id' => $note->id, 'kind' => 'accepted', 'detail' => 'ok']);
        app(InboxService::class)->fetch();

        return app(App\Modules\Fatturazione\Export\EInvoiceDataExport::class)->files(new App\Modules\Core\Contracts\Operator('u', $this->alfa->id, 'Polisportiva Alfa', OrgRole::Owner));
    });

    expect(array_keys($files))->toEqualCanonicalizing([
        'fatture-elettroniche/elenco-emesse.csv', 'fatture-elettroniche/ricevute-sdi.csv', 'fatture-elettroniche/emesse/IT12345678903_00001.xml',
        'fatture-elettroniche/elenco-ricevute.csv', 'fatture-elettroniche/ricevute/IT01234567897_IIIII.xml',
        'fatture-elettroniche/indice-conservazione.csv',
    ])->and($files['fatture-elettroniche/emesse/IT12345678903_00001.xml'])->toBe('<x/>')
        ->and($files['fatture-elettroniche/elenco-emesse.csv'])->toContain('1/2027')->toContain('Ditta Rossi S.r.l.')
        ->and($files['fatture-elettroniche/ricevute-sdi.csv'])->toContain('accepted')
        ->and($files['fatture-elettroniche/indice-conservazione.csv'])->toContain(hash('sha256', '<x/>'))->toContain('Non ancora registrata');

    // Chi non vede la contabilità non riceve nulla; un'associazione senza fatture non ha file.
    expect($this->orgContext()->run($this->alfa->id, fn () => app(App\Modules\Fatturazione\Export\EInvoiceDataExport::class)->files(new App\Modules\Core\Contracts\Operator('u', $this->alfa->id, 'Polisportiva Alfa', OrgRole::Custom, null, 'Solo anagrafica', []))))->toBe([]);
});
