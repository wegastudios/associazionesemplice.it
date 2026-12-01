<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Payments\CreditPackDues;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// IVA dei pacchetti AssoCrediti (decisione del titolare 1/12/2026): di partenza senza IVA, anche con la partita IVA;
// con IVA la riga dell'acquisto porta l'aliquota, in segreteria e online; gli acquisti già fatti non cambiano. Dati inventati.

beforeEach(function (): void {
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Delta');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->bea, $this->cash] = $this->orgContext()->run($this->org->id, function (): array {
        $bea = Person::create(['first_name' => 'Bea', 'last_name' => 'Neri', 'email' => 'bea@example.com']);
        $cash = Account::query()->sole()->id;
        app(MembershipService::class)->renewWithPayment($bea->id, $cash, 3000);
        app(CreditService::class)->savePacks("10 = 12,20\n50 = 61,00");

        return [$bea, $cash];
    });
});

/** L'incasso dell'acquisto di un pacchetto, dal prezzo. */
function packSale(string $orgId, int $cents): object
{
    return app(OrgContext::class)->run($orgId, fn (): object => DB::table('app.transactions')->where('type', 'income')
        ->where('description', 'like', 'Acquisto%')->where('amount_cents', $cents)->sole());
}

it('di partenza i pacchetti sono senza IVA, anche con la partita IVA', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set('ente.vat', '12345678903'));
    $this->actingAs($this->owner)->get('/gestionale/crediti')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('packs_vat.rate', null)->where('packs_vat.has_vat', true)
            ->where('packs_vat.rates.0', ['value' => 22, 'label' => 'IVA 22%'])->where('packs_vat.rates.4', ['value' => 0, 'label' => 'IVA esente']));
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->bea->id, 'credits' => 10, 'account_id' => $this->cash])
        ->assertSessionHasNoErrors();

    $tx = packSale($this->org->id, 1220);
    expect($tx->vat_rate)->toBeNull()->and($tx->vat_cents)->toBe(0);
});

it('con IVA la riga dell\'acquisto porta aliquota e IVA contenuta, in segreteria e online; la ricevuta la mostra', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set('ente.vat', '12345678903'));
    // Un acquisto prima della scelta: resta senza IVA.
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->bea->id, 'credits' => 50, 'account_id' => $this->cash])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->put('/gestionale/crediti/iva-pacchetti', ['with_vat' => true, 'rate' => 22])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Pacchetti con IVA 22%: vale dagli acquisti successivi, quelli già registrati non cambiano.');
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->bea->id, 'credits' => 10, 'account_id' => $this->cash])
        ->assertSessionHasNoErrors();

    $desk = packSale($this->org->id, 1220);
    expect($desk->vat_rate)->toBe(22)->and($desk->vat_cents)->toBe(220)
        ->and(packSale($this->org->id, 6100)->vat_rate)->toBeNull()
        ->and(packSale($this->org->id, 6100)->vat_cents)->toBe(0);

    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('audit.log')->where('action', 'credits.packs_vat')->count())->toBe(1);
        app(CreditPackDues::class)->settle('c:'.$this->bea->id.':50', 6100, $this->cash, now()->toDateString(), 'stripe');
        $online = DB::table('app.transactions')->where('type', 'income')->where('description', 'like', 'Acquisto%')->where('amount_cents', 6100)->where('vat_rate', 22)->sole();
        expect($online->vat_cents)->toBe(1100);
    });

    $pdf = (string) $this->actingAs($this->owner)->get("/gestionale/ricevute/{$desk->receipt_id}.pdf")->assertOk()->getContent();
    expect($pdf)->toContain('di cui imponibile 22%: 10,00');
});

it('senza partita IVA la scelta «con IVA» è rifiutata, e un\'aliquota fuori elenco pure', function (): void {
    $this->actingAs($this->owner)->get('/gestionale/crediti')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('packs_vat.has_vat', false)->where('packs_vat.rates', []));
    $this->actingAs($this->owner)->put('/gestionale/crediti/iva-pacchetti', ['with_vat' => true, 'rate' => 22])
        ->assertSessionHasErrors(['credits' => 'Senza partita IVA l\'IVA non si applica.']);

    $this->orgContext()->run($this->org->id, function (): void {
        $c = app(CreditService::class);
        expect($c->packsVat())->toBeNull()
            ->and(fn () => $c->savePacksVat(0))->toThrow(CreditError::class, 'Senza partita IVA l\'IVA non si applica.');
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        expect(fn () => $c->savePacksVat(7))->toThrow(CreditError::class, 'L\'aliquota IVA 7% non è tra quelle scelte in Aspetto fiscale.')
            ->and($c->packsVat())->toBeNull();
        // Tolta la partita IVA dopo la scelta, i pacchetti tornano senza IVA.
        $c->savePacksVat(10);
        expect($c->packsVat())->toBe(10);
        app(OrgSettings::class)->set('ente.vat', '');
        expect($c->packsVat())->toBeNull();
    });
});

it('tornare a «senza IVA» non cambia gli acquisti già registrati', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        app(CreditService::class)->savePacksVat(22);
    });
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->bea->id, 'credits' => 10, 'account_id' => $this->cash])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->put('/gestionale/crediti/iva-pacchetti', ['with_vat' => false])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Pacchetti senza IVA: vale dagli acquisti successivi, quelli già registrati non cambiano.');
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->bea->id, 'credits' => 50, 'account_id' => $this->cash])
        ->assertSessionHasNoErrors();

    expect(packSale($this->org->id, 1220)->vat_rate)->toBe(22)
        ->and(packSale($this->org->id, 1220)->vat_cents)->toBe(220)
        ->and(packSale($this->org->id, 6100)->vat_rate)->toBeNull();
});
