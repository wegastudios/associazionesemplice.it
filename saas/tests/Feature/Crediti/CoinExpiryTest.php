<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\FundYearClose;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Export\CreditiDataExport;
use App\Modules\Crediti\Services\CoinExpiryService;
use App\Modules\Crediti\Services\CoinMail;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Moneta a fine anno sociale (dal plugin, PR 1401 e 1406; decisione del titolare 1/12/2026): di partenza resta valida; se
// l'associazione la fa scadere, dalla prossima fine d'anno (mai all'indietro) scade il saldo che c'era a fine anno, una volta
// sola, senza prima nota; una sola email un mese prima; «Riattiva» con motivo, tutto o in parte, una volta sola. Anno sociale
// da gennaio a dicembre. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    Notification::fake();
    config(['saas.credits.enabled' => true, 'saas.funds.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Sigma');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->anna, $this->cash] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(CreditService::class)->adjust($anna->id, 30, 'Regalo', null);

        return [$anna, $cash];
    });
});

/** Le voci «Scaduti…» dei soci. */
function expiredEntries(): array
{
    return DB::table('app.credit_entries')->where('kind', 'expire')->orderBy('delta')->get(['person_id', 'delta', 'label'])->all();
}

function switchExpiryOn(): void
{
    app(CoinExpiryService::class)->set(true);
}

it('di partenza la moneta resta valida: a fine anno non scade nulla e il regolamento dice che non scade', function (): void {
    $this->travelTo(new DateTimeImmutable('2027-01-01 08:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();

    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(CoinExpiryService::class)->on())->toBeFalse()
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(30)
            ->and(expiredEntries())->toBe([])
            ->and(app(CourseCoinService::class)->rulesDraft())->toContain('AssoCrediti non scadono: restano disponibili anche negli anni sociali successivi.');
    });
    Notification::assertNothingSent();
});

it('con «la moneta non usata scade» scade il saldo di fine anno, mai più di quello di adesso, una volta sola e senza prima nota', function (): void {
    $this->actingAs($this->owner)->put('/gestionale/crediti/regole', ['months' => true, 'refund_in_coins' => true, 'for_minors' => true, 'year_end' => 'expire'])
        ->assertSessionHasNoErrors();
    $bea = $this->orgContext()->run($this->org->id, function (): Person {
        expect(app(OrgSettings::class)->get(CreditService::YEAR_END_SINCE))->toBe('2026-03-10')
            ->and(app(CourseCoinService::class)->rulesDraft())->toContain('AssoCrediti non usati scadono alla fine dell\'anno sociale. Un mese prima l\'associazione avvisa chi ha un saldo.');
        $bea = Person::create(['first_name' => 'Bea', 'last_name' => 'Neri', 'email' => 'bea@example.com']);
        app(CreditService::class)->adjust($bea->id, 40, 'Regalo', null);

        return $bea;
    });

    // Il primo giorno del nuovo anno, prima del lavoro: Anna riceve altri 15, Bea ne perde 25.
    $this->travelTo(new DateTimeImmutable('2027-01-01 07:00:00'));
    $tx = $this->orgContext()->run($this->org->id, function () use ($bea): int {
        app(CreditService::class)->adjust($this->anna->id, 15, 'Regalo di gennaio', null);
        app(CreditService::class)->adjust($bea->id, -25, 'Correzione', null);

        return DB::table('app.transactions')->count();
    });
    $this->artisan('saas:credits:year-end')->assertSuccessful();
    $this->artisan('saas:credits:year-end')->assertSuccessful();

    $this->orgContext()->run($this->org->id, function () use ($bea, $tx): void {
        $c = app(CreditService::class);
        // Anna: 30 a fine anno → scadono 30, restano i 15 nuovi. Bea: 40 a fine anno ma 15 adesso → ne scadono 15.
        expect($c->balance($this->anna->id))->toBe(15)->and($c->balance($bea->id))->toBe(0)
            ->and(array_map(static fn (object $e): array => [$e->person_id, $e->delta, $e->label], expiredEntries()))->toBe([
                [$this->anna->id, -30, 'Scaduti a fine anno sociale 2026'],
                [$bea->id, -15, 'Scaduti a fine anno sociale 2026'],
            ])
            ->and(DB::table('app.transactions')->count())->toBe($tx)
            ->and($c->expireBalance($this->anna->id, 30, 'Scaduti a fine anno sociale 2026'))->toBe(0)
            ->and(DB::table('audit.log')->where('action', 'credits.year_end')->count())->toBe(1);
    });

    // Nei movimenti dell'area soci la scadenza si vede; il saldo di Anna non scade più fino al 31/12/2027.
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(CreditService::class)->summary($this->anna->id);
        expect($s['expires_on'] ?? null)->toBe('2027-12-31')
            ->and(array_column($s['recent'] ?? [], 'label'))->toContain('Scaduti a fine anno sociale 2026');
    });
});

it('mai all\'indietro: accesa dopo la fine dell\'anno, l\'anno passato non scade; scade il prossimo', function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-01 09:00:00'));
    $this->orgContext()->run($this->org->id, fn () => switchExpiryOn());
    $this->artisan('saas:credits:year-end')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => expect(expiredEntries())->toBe([])
        ->and(app(CreditService::class)->balance($this->anna->id))->toBe(30));

    $this->travelTo(new DateTimeImmutable('2028-01-01 08:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => expect(array_column(expiredEntries(), 'label'))->toBe(['Scaduti a fine anno sociale 2027'])
        ->and(app(CreditService::class)->balance($this->anna->id))->toBe(0));
});

it('avvisa una volta sola dal trentesimo giorno prima della fine, al tutore per il minore, anche se poi il saldo cambia', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        switchExpiryOn();
        $luca = Person::create(['first_name' => 'Luca', 'last_name' => 'Rossi', 'birth_date' => '2015-06-01']);
        $marta = Person::create(['first_name' => 'Marta', 'last_name' => 'Rossi', 'email' => 'marta@example.com']);
        DB::table('app.guardians')->insert(['org_id' => $this->org->id, 'person_id' => $luca->id, 'guardian_person_id' => $marta->id]);
        app(CreditService::class)->adjust($luca->id, 10, 'Regalo', null);
    });

    $this->travelTo(new DateTimeImmutable('2026-11-30 09:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travelTo(new DateTimeImmutable('2026-12-01 09:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => app(CreditService::class)->adjust($this->anna->id, 5, 'Regalo', null));
    $this->travelTo(new DateTimeImmutable('2026-12-20 09:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();

    Notification::assertSentOnDemandTimes(CoinMail::class, 2);
    Notification::assertSentOnDemand(CoinMail::class, fn (CoinMail $n, array $c, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'anna@example.com'
        && $n->subject === 'I tuoi AssoCrediti scadono il 31/12/2026'
        && str_contains($n->lines[0], 'hai ancora 30 AssoCrediti da usare. Come stabilito da Circolo Sigma, AssoCrediti non usati scadono alla fine dell\'anno sociale, il 31/12/2026.'));
    Notification::assertSentOnDemand(CoinMail::class, fn (CoinMail $n, array $c, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'marta@example.com'
        && $n->greeting === 'Ciao Marta,' && str_starts_with($n->lines[0], 'per Luca hai ancora 10 AssoCrediti'));
});

it('riattiva tutto o in parte, una volta sola, con il motivo, senza prima nota', function (): void {
    $this->orgContext()->run($this->org->id, fn () => switchExpiryOn());
    $this->travelTo(new DateTimeImmutable('2027-01-01 08:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();

    $entry = $this->orgContext()->run($this->org->id, fn (): string => (string) DB::table('app.credit_entries')->where('kind', 'expire')->value('id'));
    $this->actingAs($this->owner)->get('/gestionale/crediti')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('revivable.0.id', $entry)->where('revivable.0.left', 30)->where('rules.year_end', 'expire')
            ->where('expiry.end', '31/12/2027')->where('movements.0.kind_label', 'Scaduti'));

    $this->actingAs($this->owner)->post("/gestionale/crediti/scaduti/{$entry}/riattiva", ['credits' => 20, 'reason' => ''])
        ->assertSessionHasErrors(['credits' => 'Scrivi il motivo della riattivazione.']);
    $this->actingAs($this->owner)->post("/gestionale/crediti/scaduti/{$entry}/riattiva", ['credits' => 31, 'reason' => 'troppo'])
        ->assertSessionHasErrors(['credits' => 'Puoi riattivare al massimo 30 AssoCrediti.']);
    $tx = $this->orgContext()->run($this->org->id, fn (): int => DB::table('app.transactions')->count());
    $this->actingAs($this->owner)->post("/gestionale/crediti/scaduti/{$entry}/riattiva", ['credits' => 20, 'reason' => 'Malattia documentata'])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Riattivati 20 AssoCrediti: tornano nel saldo come nuovi, senza incasso.');
    $this->actingAs($this->owner)->post("/gestionale/crediti/scaduti/{$entry}/riattiva", ['credits' => 5, 'reason' => 'Ancora'])
        ->assertSessionHasErrors(['credits' => 'Questa scadenza è già stata riattivata.']);

    $this->orgContext()->run($this->org->id, function () use ($entry, $tx): void {
        $c = app(CreditService::class);
        $revive = DB::table('app.credit_entries')->where('kind', 'revive')->sole();
        expect($c->balance($this->anna->id))->toBe(20)
            ->and(DB::table('app.transactions')->count())->toBe($tx)
            ->and($revive->ref_id)->toBe($entry)->and($revive->reason)->toBe('Malattia documentata')
            ->and($revive->label)->toBe('Riattivati da «Scaduti a fine anno sociale 2026» — motivo: Malattia documentata')
            ->and($c->revivable())->toBe([])
            ->and(fn () => $c->revive($entry, 1, 'di nuovo', null))->toThrow(CreditError::class, 'Questa scadenza è già stata riattivata.');
    });
});

it('nei fondi scade solo la parte in moneta di fine anno; si riattiva una volta sola, anche in un fondo liquidato', function (): void {
    [$marco, $yoga, $gita, $gita2] = $this->orgContext()->run($this->org->id, function (): array {
        switchExpiryOn();
        $f = app(FundService::class);
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => 'volunteer']);
        $yoga = $f->create('Yoga', null, $marco->id, 0, null);
        $f->shareCoins($yoga, 12, '2026-03-10', 'Quota del mese pagato in moneta');
        $f->deposit($yoga, 1000, '2026-03-10');
        $gita = $f->create('Gita', null, $this->anna->id, 0, null);
        $f->shareCoins($gita, 4, '2026-03-10', 'Quota');
        $gita2 = $f->create('Gita', null, $this->anna->id, 0, null);
        $f->shareCoins($gita2, 2, '2026-03-10', 'Quota');

        return [$marco, $yoga, $gita, $gita2];
    });

    $this->travelTo(new DateTimeImmutable('2027-01-01 07:00:00'));
    $this->orgContext()->run($this->org->id, fn () => app(FundService::class)->shareCoins($yoga, 3, '2027-01-01', 'Quota di gennaio'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();

    $this->orgContext()->run($this->org->id, function () use ($yoga, $gita, $gita2): void {
        $f = app(FundService::class);
        // Yoga: 12 a fine anno → scadono 12, restano i 3 di gennaio; gli euro non si toccano.
        expect($f->coins($yoga))->toBe(3)->and($f->balance($yoga))->toBe(1000)->and($f->coins($gita))->toBe(0)->and($f->coins($gita2))->toBe(0)
            ->and(DB::table('app.fund_entries')->where('kind', 'expire')->count())->toBe(3)
            ->and(app(FundService::class)->expireCoins('2026-12-31', '2027-01-01', 'Scaduti a fine anno sociale 2026'))->toBe(0);
        // I due fondi della gita si liquidano (sono a zero).
        $f->settle($gita, $this->cash, null, '2027-01-02', true, null);
        $f->settle($gita2, $this->cash, null, '2027-01-02', true, null);
    });

    $expired = fn (string $fund): string => $this->orgContext()->run($this->org->id, fn (): string => (string) DB::table('app.fund_entries')->where('fund_id', $fund)->where('kind', 'expire')->value('id'));
    $this->actingAs($this->owner)->get('/gestionale/fondi')->assertOk()->assertInertia(fn (Assert $page) => $page->has('expired', 3));
    $tx = $this->orgContext()->run($this->org->id, fn (): int => DB::table('app.transactions')->count());

    $this->actingAs($this->owner)->post('/gestionale/fondi/scaduti/'.$expired($yoga).'/riattiva', ['coins' => 5, 'reason' => 'Lezioni recuperate'])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Riattivati 5 AssoCrediti nel fondo, senza incasso.');
    $this->actingAs($this->owner)->post('/gestionale/fondi/scaduti/'.$expired($yoga).'/riattiva', ['coins' => 1, 'reason' => 'Ancora'])
        ->assertSessionHasErrors(['ledger' => 'Questa scadenza è già stata riattivata.']);

    $this->orgContext()->run($this->org->id, function () use ($yoga, $gita, $gita2, $expired, $tx): void {
        $f = app(FundService::class);
        expect($f->coins($yoga))->toBe(8)->and($f->balance($yoga))->toBe(1000)
            ->and(fn () => $f->reviveCoins($expired($gita), 1, ' ', '2027-01-02'))->toThrow(LedgerError::class, 'Scrivi il motivo della riattivazione.')
            ->and(fn () => $f->reviveCoins($expired($gita), 5, 'Troppo', '2027-01-02'))->toThrow(LedgerError::class, 'Puoi riattivare al massimo 4 AssoCrediti.');

        // Fondo liquidato, nessun altro aperto dello stesso referente e attività: un fondo nuovo con lo stesso nome.
        $new = $f->reviveCoins($expired($gita), 4, 'Gita rinviata', '2027-01-02');
        $row = DB::table('app.funds')->where('id', $new)->first();
        expect($new)->not->toBe($gita)->and($row->name)->toBe('Gita')->and($row->person_id)->toBe($this->anna->id)->and($row->closed_at)->toBeNull()
            ->and($f->coins($new))->toBe(4)
            ->and(json_decode((string) DB::table('audit.log')->where('action', 'fund.created')->where('subject_id', $new)->value('details'), true))->toMatchArray(['from_fund' => $gita])
            ->and(fn () => $f->reviveCoins($expired($gita), 1, 'Ancora', '2027-01-02'))->toThrow(LedgerError::class, 'Questa scadenza è già stata riattivata.');

        // Un altro fondo liquidato dello stesso referente e attività: la moneta va nel fondo aperto.
        expect($f->reviveCoins($expired($gita2), 2, 'Gita rinviata', '2027-01-02'))->toBe($new)
            ->and($f->coins($new))->toBe(6)
            ->and(DB::table('app.transactions')->count())->toBe($tx)
            ->and($f->expiredCoins())->toBe([]);
    });
});

it('la nota alla chiusura dell\'anno dice che la moneta dei fondi scade', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        switchExpiryOn();
        $f = app(FundService::class);
        $f->shareCoins($f->create('Yoga', null, null, 0, null), 3, '2026-03-10', 'Quota');
        $notes = app(FundYearClose::class)->notes(2026, '2026-01-01', '2026-12-31');
        expect($notes[0] ?? '')->toContain('Nei fondi restano 3 AssoCrediti')->toContain('scade il primo giorno del nuovo anno sociale, il 01/01/2027.');
    });
});

it('con la moneta spenta per l\'associazione il lavoro la salta', function (): void {
    $this->orgContext()->run($this->org->id, fn () => switchExpiryOn());
    app(Features::class)->set($this->org->id, Feature::Credits, FeatureSetting::Off, null);
    $this->travelTo(new DateTimeImmutable('2027-01-01 08:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();

    $this->orgContext()->run($this->org->id, fn () => expect(expiredEntries())->toBe([])
        ->and(app(OrgSettings::class)->get(CoinExpiryService::DONE))->toBeNull());
    Notification::assertNothingSent();
});

it('l\'esportazione completa contiene scadenze e riattivazioni', function (): void {
    $this->orgContext()->run($this->org->id, fn () => switchExpiryOn());
    $this->travelTo(new DateTimeImmutable('2027-01-01 08:00:00'));
    $this->artisan('saas:credits:year-end')->assertSuccessful();
    $this->orgContext()->run($this->org->id, function (): void {
        $c = app(CreditService::class);
        $c->revive((string) DB::table('app.credit_entries')->where('kind', 'expire')->value('id'), 10, 'Malattia', null);
        $op = new Operator('00000000-0000-7000-8000-000000000001', $this->org->id, $this->org->name, OrgRole::Admin);
        $csv = app(CreditiDataExport::class)->files($op)['moneta-interna/movimenti.csv'] ?? '';
        expect($csv)->toBeString()->toContain('scadenza')->toContain('-30')->toContain('riattivazione')->toContain('Malattia');
    });
});
