<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Crediti\Contracts\CoinName;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Export\CreditiDataExport;
use App\Modules\Crediti\Payments\CreditPackDues;
use App\Modules\Crediti\Rules\CreditRules;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Moneta interna (AssoCrediti), passo D1: saldo dai movimenti, spesa sotto blocco, rettifica, pacchetti, nome. Dati inventati.

beforeEach(function (): void {
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Gamma');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->anna, $this->guest] = $this->orgContext()->run($this->org->id, function (): array {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, Account::query()->sole()->id, 3000);

        return [$anna, Person::create(['first_name' => 'Ospite', 'last_name' => 'Prova', 'type' => MemberType::Guest->value, 'phone' => '333 7654321', 'host_person_id' => $anna->id])];
    });
});

it('il saldo è la somma dei movimenti; la spesa non lo porta sotto zero', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $c = app(CreditService::class);
        expect($c->balance($this->anna->id))->toBe(0);
        $c->buy($this->anna->id, 10, 'Acquisto di 10 AssoCrediti in segreteria', 'desk');
        $c->spend($this->anna->id, 4, 'Campo 1', 'reservation');
        $c->refund($this->anna->id, 1, 'Annullata', 'reservation');
        expect($c->balance($this->anna->id))->toBe(7)
            ->and(fn () => $c->spend($this->anna->id, 8, 'Troppo', 'reservation'))->toThrow(CreditError::class, 'Saldo insufficiente: 7 AssoCrediti, ne servono 8.')
            ->and($c->balance($this->anna->id))->toBe(7)
            ->and($c->outstanding())->toBe(7)
            ->and(DB::table('audit.log')->where('action', 'credits.spent')->count())->toBe(1);
    });
});

it('la moneta è solo dei soci', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        expect(fn () => app(CreditService::class)->buy($this->guest->id, 5, 'x', 'desk'))->toThrow(CreditError::class, 'AssoCrediti: solo per i soci.');
    });
});

it('rettifica a mano: serve il motivo e il saldo non scende sotto zero', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $c = app(CreditService::class);
        expect(fn () => $c->adjust($this->anna->id, 5, ' ', null))->toThrow(CreditError::class, 'Scrivi il motivo della rettifica.')
            ->and(fn () => $c->adjust($this->anna->id, 0, 'Regalo', null))->toThrow(CreditError::class, 'Indica la quantità da aggiungere o togliere.')
            ->and(fn () => $c->adjust($this->anna->id, -1, 'Errore', null))->toThrow(CreditError::class, 'Il saldo non può scendere sotto zero.');
        $c->adjust($this->anna->id, 5, 'Regalo di compleanno', null);
        $c->adjust($this->anna->id, -2, 'Errore di battitura', null);
        expect($c->balance($this->anna->id))->toBe(3)
            ->and($c->movements()[0]['label'])->toBe('Errore di battitura');
    });
});

it('pacchetti dal testo del modulo, con i messaggi del plugin', function (): void {
    expect(CreditRules::parsePacks("50 = 45,00\n10 = 10"))->toBe([['credits' => 10, 'price_cents' => 1000], ['credits' => 50, 'price_cents' => 4500]])
        ->and(CreditRules::packsText([['credits' => 10, 'price_cents' => 1000]]))->toBe('10 = 10,00')
        ->and(fn () => CreditRules::parsePacks('dieci = 10'))->toThrow(CreditError::class, 'Pacchetti, riga 1: scrivi ad esempio')
        ->and(fn () => CreditRules::parsePacks("10 = 10\n10 = 9"))->toThrow(CreditError::class, 'Pacchetti, riga 2: c\'è già un pacchetto con questa quantità (10).')
        ->and(fn () => CreditRules::parsePacks('5 = 0,30'))->toThrow(CreditError::class, 'almeno 0,50 €')
        ->and(fn () => CreditRules::parsePacks(implode("\n", array_map(static fn (int $i): string => $i.' = 1', range(1, 13)))))->toThrow(CreditError::class, 'Al massimo 12 pacchetti.');
});

it('nome della moneta: uno solo vale per entrambi, avviso se somiglia a una valuta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $c = app(CreditService::class);
        expect($c->coinName()->n(1))->toBe('1 AssoCredito')->and($c->coinName()->n(20))->toBe('20 AssoCrediti');
        expect($c->saveName('Stella', ''))->toBe('');
        expect($c->coinName())->toEqual(new CoinName('Stella', 'Stella'));
        expect($c->saveName('Euro bucks', 'Euro bucks'))->toContain('somiglia a una valuta vera')
            ->and(fn () => CreditRules::cleanName('Punti <b>'))->toThrow(CreditError::class, 'non si usano il simbolo')
            ->and(fn () => CreditRules::cleanName('123'))->toThrow(CreditError::class, 'almeno una lettera');
    });
});

it('la pagina c\'è solo con l\'interruttore acceso; salva pacchetti e rettifiche', function (): void {
    $this->actingAs($this->owner)->get('/gestionale/crediti')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Crediti/Pagina')->where('coin.plural', 'AssoCrediti')->where('outstanding', '0 AssoCrediti'));
    $this->actingAs($this->owner)->put('/gestionale/crediti/pacchetti', ['packs' => "10 = 10,00\n50 = 45,00"])->assertSessionHas('status', 'Pacchetti salvati.');
    $this->actingAs($this->owner)->post('/gestionale/crediti/rettifica', ['person_id' => $this->anna->id, 'delta' => 3, 'note' => 'Regalo'])->assertSessionHas('status', 'Rettifica registrata.');
    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(CreditService::class)->packs())->toHaveCount(2)->and(app(CreditService::class)->balance($this->anna->id))->toBe(3);
    });

    config(['saas.credits.enabled' => false]);
    $this->actingAs($this->owner)->get('/gestionale/crediti')->assertNotFound();
});

it('vendita in segreteria: l\'incasso in prima nota come «Altre entrate» e le unità subito sul saldo', function (): void {
    $this->actingAs($this->owner)->put('/gestionale/crediti/pacchetti', ['packs' => '10 = 10,00']);
    $cash = $this->orgContext()->run($this->org->id, fn (): string => Account::query()->sole()->id);
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->anna->id, 'credits' => 10, 'account_id' => $cash])
        ->assertSessionHasNoErrors()->assertSessionHas('status');
    $this->actingAs($this->owner)->post('/gestionale/crediti/vendita', ['person_id' => $this->anna->id, 'credits' => 7, 'account_id' => $cash])
        ->assertSessionHasErrors(['credits' => 'Scegli uno dei pacchetti in vendita.']);

    $this->orgContext()->run($this->org->id, function (): void {
        $tx = DB::table('app.transactions')->where('type', 'income')->where('person_id', $this->anna->id)->where('description', 'like', 'Acquisto%')->sole();
        expect($tx->amount_cents)->toBe(1000)->and($tx->description)->toBe('Acquisto AssoCrediti: 10')->and($tx->receipt_id)->not->toBeNull()
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(10)
            ->and(app(CreditService::class)->recent($this->anna->id)[0]['label'])->toBe('Acquisto di 10 AssoCrediti in segreteria');
    });
});

it('ricarica online: i pacchetti sono voci da scegliere, non dovute; all\'incasso entrata e poi unità', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(CreditService::class)->savePacks("10 = 10,00\n50 = 45,00");
        $dues = app(CreditPackDues::class);
        expect($dues->dues([$this->anna->id]))->toBe([])
            ->and(array_column($dues->choices([$this->anna->id, $this->guest->id]), 'key'))->toBe(['c:'.$this->anna->id.':10', 'c:'.$this->anna->id.':50'])
            ->and($dues->choices([$this->anna->id])[1]['label'])->toBe('50 AssoCrediti');

        $dues->settle('c:'.$this->anna->id.':50', 4500, Account::query()->sole()->id, now()->toDateString(), 'stripe');
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(50)
            ->and(app(CreditService::class)->recent($this->anna->id)[0]['label'])->toBe('Acquisto online di 50 AssoCrediti')
            ->and(app(CreditService::class)->summary($this->anna->id)['balance_label'])->toBe('50 AssoCrediti')
            ->and(app(CreditService::class)->summary($this->guest->id))->toBeNull();

        config(['saas.credits.enabled' => false]);
        expect($dues->choices([$this->anna->id]))->toBe([]);
    });
});

it('la moneta c\'è solo nei piani Media e Grande, come i due Pro del plugin', function (): void {
    $plan = function (?string $plan): void {
        app()->instance(Entitlements::class, new class($plan) implements Entitlements
        {
            public function __construct(private ?string $plan) {}

            public function for(string $orgId): OrgEntitlements
            {
                return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null, null, $this->plan);
            }
        });
    };
    $this->orgContext()->run($this->org->id, function () use ($plan): void {
        $plan('piccola');
        expect(app(CreditService::class)->enabled())->toBeFalse();
        $plan('media');
        expect(app(CreditService::class)->enabled())->toBeTrue();
        $plan('grande');
        expect(app(CreditService::class)->enabled())->toBeTrue();
        $plan(null);
        expect(app(CreditService::class)->enabled())->toBeTrue();
    });
});

it('la moneta interna è nell\'esportazione completa', function (): void {
    $files = $this->orgContext()->run($this->org->id, function (): array {
        $op = new Operator('00000000-0000-7000-8000-000000000001', $this->org->id, $this->org->name, OrgRole::Admin);

        return app(CreditiDataExport::class)->files($op);
    });
    expect(array_keys($files))->toBe(['moneta-interna/movimenti.csv', 'moneta-interna/pacchetti.csv', 'moneta-interna/mesi-dei-corsi.csv']);
});
