<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiState;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Rules\InvoiceLimits;
use App\Modules\Fatturazione\Rules\InvoiceRules;
use App\Modules\Fatturazione\Services\QuotaService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Inertia\Testing\AssertableInertia as Assert;

// Pagine della fattura elettronica con il ponte finto: dati inventati, nessun invio reale.

/** @param  list<string>  $orgs  associazioni con il pacchetto (50 → 2 fatture l'anno per le prove) */
function einvPackages(array $orgs): void
{
    app()->forgetScopedInstances();
    app()->forgetInstance(QuotaService::class);
    app()->instance(Entitlements::class, new readonly class($orgs) implements Entitlements
    {
        /** @param  list<string>  $orgs */
        public function __construct(private array $orgs) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, in_array($orgId, $this->orgs, true) ? ['einvoice' => ['yearly' => 2]] : [], null);
        }
    });
}

/** @return array<string, mixed> */
function einvForm(string $date, array $overrides = []): array
{
    return $overrides + [
        'type' => 'TD01', 'date' => $date, 'regime' => 'RF01', 'buyer_kind' => 'company', 'buyer_name' => 'Ditta Rossi S.r.l.',
        'buyer_vat' => '01234567897', 'buyer_street' => 'Via Milano 3', 'buyer_zip' => '20121', 'buyer_city' => 'Milano', 'buyer_province' => 'mi',
        'buyer_country' => 'IT', 'recipient_code' => '0000000',
        'lines' => [['description' => 'Pubblicità sul sito', 'quantity' => '1', 'price' => '500,00', 'vat_rate' => 22]],
        'payment_mode' => 'MP05', 'iban' => 'IT60 X054 2811 1010 0000 0123 456',
    ];
}

beforeEach(function (): void {
    config(['saas.einvoice.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    einvPackages([$this->alfa->id]);
    $this->orgContext()->run($this->alfa->id, function (): void {
        $s = app(OrgSettings::class);
        $s->set('ente.vat', '12345678903');
        $s->set('ente.tax_code', '12345678903');
        $s->set('ente.address', 'Via Roma 10');
        $s->set('ente.zip', '00184');
        $s->set('ente.city', 'Roma');
        $s->set('ente.province', 'RM');
    });
    $this->date = now('Europe/Rome')->toDateString();
});

it('senza pacchetto le pagine non esistono', function (): void {
    einvPackages([]);
    $this->actingAs($this->anna)->get('/gestionale/fatture')->assertNotFound();
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date))->assertNotFound();
});

it('mostra l\'elenco con la quota', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/fatture')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Fatturazione/Elenco')->where('quota.remaining', 2)->where('quota.active', true)->where('canEdit', true)->where('hasArchive', false)->has('invoices', 0));
    $this->actingAs($this->anna)->get('/gestionale/fatture/nuova')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Fatturazione/Nuova')->where('type', 'TD01')->where('seller.name', 'Polisportiva Alfa'));
});

it('con il ponte finto l\'elenco e il dettaglio dicono che è una simulazione; con quello del portale no', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date))->assertSessionHasNoErrors();
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    foreach (['/gestionale/fatture', "/gestionale/fatture/{$row->id}"] as $url) {
        $this->actingAs($this->anna)->get($url)->assertInertia(fn (Assert $page) => $page->where('simulated', true));
    }
    config(['saas.einvoice_bridge' => 'portal']);
    $this->actingAs($this->anna)->get('/gestionale/fatture')->assertInertia(fn (Assert $page) => $page->where('simulated', false));
});

it('regime, nature e bollo vengono dalle regole fiscali, con i valori di legge di partenza', function (): void {
    $rules = app(FiscalRules::class);
    expect(array_keys($rules->all()))->toContain('fatturazione.regime', 'fatturazione.bollo_soglia', 'fatturazione.bollo_importo', 'fatturazione.natura_n2_1', 'fatturazione.natura_n7')
        ->and($rules->choice('fatturazione.regime', $this->date))->toBe('RF01')
        ->and($rules->int('fatturazione.bollo_soglia', $this->date))->toBe(7747)
        ->and($rules->int('fatturazione.bollo_importo', $this->date))->toBe(200)
        ->and($rules->bool('fatturazione.natura_n2_1', $this->date))->toBeTrue();

    $limits = InvoiceLimits::forDate($this->date);
    expect($limits->natures)->toBe(InvoiceRules::NATURES)->and(InvoiceLimits::euro(7747))->toBe('77,47')->and(InvoiceLimits::euro(200))->toBe('2');
    $this->actingAs($this->anna)->get('/gestionale/fatture/nuova')->assertInertia(fn (Assert $page) => $page
        ->where('defaultRegime', 'RF01')->where('natures', InvoiceRules::NATURES));
});

it('salva la bozza, la emette, la invia e segue lo stato fino all\'esito', function (): void {
    $res = $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date))->assertSessionHasNoErrors();
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    $res->assertRedirect("/gestionale/fatture/{$row->id}");
    expect($row->status)->toBe('draft')->and($row->total_cents)->toBe(61000);

    $this->actingAs($this->anna)->get("/gestionale/fatture/{$row->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Fatturazione/Dettaglio')->where('invoice.status', 'draft')->where('invoice.total', '610.00')->where('problems', []));

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/emetti")->assertSessionHasNoErrors();
    $issued = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    expect($issued->status)->toBe('issued')->and($issued->number)->toBe('1/'.$issued->year);
    $this->actingAs($this->anna)->get("/gestionale/fatture/{$row->id}/xml")->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    $pdf = $this->actingAs($this->anna)->get("/gestionale/fatture/{$row->id}/pdf");
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF');

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/invia")->assertSessionHasNoErrors();
    $sent = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    expect($sent->status)->toBe('queued');

    app(SdiBridge::class)->simulate((string) $sent->bridge_id, SdiState::Accepted);
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/stato")->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole()->status))->toBe('accepted');
});

it('una bozza con errori si salva ma non si emette, e si può eliminare; una emessa no', function (): void {
    // Cliente senza partita IVA né codice fiscale.
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date, ['buyer_vat' => null]))->assertSessionHasNoErrors();
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    $this->actingAs($this->anna)->get("/gestionale/fatture/{$row->id}")->assertInertia(fn (Assert $page) => $page->where('problems.0', 'Cliente: serve la partita IVA o il codice fiscale.'));
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/emetti")->assertSessionHasErrors('invoice');
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole()->status))->toBe('draft');
    $this->actingAs($this->anna)->delete("/gestionale/fatture/{$row->id}")->assertRedirect('/gestionale/fatture');
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->count()))->toBe(0);

    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date));
    $ok = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$ok->id}/emetti");
    $this->actingAs($this->anna)->delete("/gestionale/fatture/{$ok->id}")->assertSessionHasErrors('invoice');
});

it('indica da sola la marca da bollo sopra 77,47 euro senza IVA', function (): void {
    $form = einvForm($this->date, ['lines' => [['description' => 'Cessione', 'quantity' => '1', 'price' => '100', 'vat_rate' => 0, 'nature' => 'N4']]]);
    $this->actingAs($this->anna)->post('/gestionale/fatture', $form)->assertSessionHasNoErrors();
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    expect($row->invoice['stamp_duty'])->toBeTrue();
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/emetti")->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole()->xml))->toContain('<BolloVirtuale>SI</BolloVirtuale>');
});

it('la nota di credito richiede la fattura emessa e ne riporta numero e data', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date, ['type' => 'TD04']))->assertSessionHasErrors('related_id');
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date));
    $inv = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$inv->id}/emetti");
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date, ['type' => 'TD04', 'related_id' => $inv->id]))->assertSessionHasNoErrors();
    $note = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->where('type', 'TD04')->sole());
    expect($note->invoice['related_number'])->toBe('1/'.$inv->year)->and($note->related_id)->toBe($inv->id);
});

it('rifiuta quantità e prezzi che non sono numeri e un\'altra associazione non vede le fatture', function (): void {
    $bad = einvForm($this->date, ['lines' => [['description' => 'x', 'quantity' => 'molte', 'price' => '5', 'vat_rate' => 22]]]);
    $this->actingAs($this->anna)->post('/gestionale/fatture', $bad)->assertSessionHasErrors('lines');

    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date));
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    $beta = $this->createOrg('Circolo Beta');
    $bea = $this->createUser('bea@example.com', twoFactor: true);
    $this->addOperator($beta, $bea, OrgRole::Owner);
    einvPackages([$this->alfa->id, $beta->id]);
    $this->actingAs($bea)->get("/gestionale/fatture/{$row->id}")->assertNotFound();
});

it('registra la fattura emessa nella prima nota senza ricevuta, una volta sola, e la toglie', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date))->assertSessionHasNoErrors();
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    [$account, $category] = $this->orgContext()->run($this->alfa->id, fn () => [
        app(Ledger::class)->openAccounts()[0]['id'], app(Ledger::class)->incomeCategories()[0]['id'],
    ]);
    $form = ['account_id' => $account, 'date' => $this->date, 'method' => 'bank_transfer', 'category_id' => $category];

    // Una bozza non si registra.
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/prima-nota", $form)->assertSessionHasErrors('invoice');

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/emetti");
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/prima-nota", $form)->assertSessionHasNoErrors();
    $reg = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    expect($reg->ledger_ids)->toHaveCount(1);
    $live = $this->orgContext()->run($this->alfa->id, fn () => app(Ledger::class)->liveAmounts($reg->ledger_ids));
    expect($live)->toBe([$reg->ledger_ids[0] => 61000]);

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/prima-nota", $form)->assertSessionHasErrors('invoice');
    $this->actingAs($this->anna)->get("/gestionale/fatture/{$row->id}")->assertInertia(fn (Assert $page) => $page->where('ledger.registered', true)->where('ledger.can', false));

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$row->id}/prima-nota/togli")->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole()->ledger_ids))->toBeNull();
    expect($this->orgContext()->run($this->alfa->id, fn () => app(Ledger::class)->liveAmounts($reg->ledger_ids)))->toBe([]);
});

it('la nota di credito si registra come storno solo se la fattura è in prima nota, e si toglie prima la nota', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date));
    $inv = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$inv->id}/emetti");
    [$account, $category] = $this->orgContext()->run($this->alfa->id, fn () => [
        app(Ledger::class)->openAccounts()[0]['id'], app(Ledger::class)->incomeCategories()[0]['id'],
    ]);
    $form = ['account_id' => $account, 'date' => $this->date, 'category_id' => $category];

    $this->actingAs($this->anna)->post('/gestionale/fatture', einvForm($this->date, ['type' => 'TD04', 'related_id' => $inv->id]));
    $note = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->where('type', 'TD04')->sole());
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$note->id}/emetti");
    // La fattura non è ancora in prima nota.
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$note->id}/prima-nota", $form)->assertSessionHasErrors('invoice');

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$inv->id}/prima-nota", $form)->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$note->id}/prima-nota", $form)->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->findOrFail($note->id)->ledger_ids))->toHaveCount(1);

    $this->actingAs($this->anna)->post("/gestionale/fatture/{$inv->id}/prima-nota/togli")->assertSessionHasErrors('invoice');
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$note->id}/prima-nota/togli")->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post("/gestionale/fatture/{$inv->id}/prima-nota/togli")->assertSessionHasNoErrors();
});

it('la prova da riga di comando emette e invia una fattura inventata, e si rifiuta con la funzione spenta', function (): void {
    $this->artisan('saas:einvoice:trial', ['slug' => $this->alfa->slug, '--waits' => 1])
        ->expectsOutputToContain('Esito: queued')->assertExitCode(1);
    $row = $this->orgContext()->run($this->alfa->id, fn () => EInvoice::query()->sole());
    expect($row->status)->toBe('queued')->and($row->number)->toBe('1/'.$row->year)->and($row->invoice['seller']['name'])->toBe('Polisportiva Alfa');

    config(['saas.einvoice.enabled' => false]);
    app()->forgetScopedInstances();
    app()->forgetInstance(Features::class);
    $this->artisan('saas:einvoice:trial', ['slug' => $this->alfa->slug])->expectsOutputToContain('spenta')->assertExitCode(1);
});
