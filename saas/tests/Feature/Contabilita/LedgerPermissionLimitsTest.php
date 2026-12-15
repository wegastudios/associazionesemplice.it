<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Access\Memberships;
use App\Modules\Core\Access\OrgMembers;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Dati di prova inventati.
beforeEach(function (): void {
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    $this->owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->year = now()->format('Y');
    $this->employee = function (array $denied): User {
        $members = app(OrgMembers::class);
        $owner = app(Memberships::class)->find($this->owner->id, $this->org->id) ?? throw new RuntimeException('manca');
        $user = $members->invite($this->org, 'dip'.uniqid().'@example.com', 'Dina Dipendente', OrgRole::Employee, $owner);
        User::query()->whereKey($user->id)->update(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $members->setDeniedAbilities($this->org, $user->id, $denied, $owner);

        return $user->fresh() ?? $user;
    };
});

it('importa solo le righe del tipo per cui chi importa ha il permesso e dice quali ha scartato', function (): void {
    $y = $this->year;
    $csv = "Data;Tipo;Conto;Voce;Importo;Descrizione\n"
        ."10/01/{$y};Entrata;Cassa contanti;Quota associativa;30,00;Quota\n"
        ."12/01/{$y};Uscita;Cassa contanti;Affitto sala;20,00;Sala\n";
    $upload = fn (string $text = '') => UploadedFile::fake()->createWithContent('pn.csv', str_replace('30,00;Quota', '30,00;Quota'.$text, $csv));

    $this->actingAs(($this->employee)(['accounting.expense']));
    $this->followingRedirects()->post('/gestionale/prima-nota/importa', ['file' => $upload(), 'apply' => true])
        ->assertInertia(fn (Assert $page) => $page->where('job.status', 'done')->where('job.result.income', 1)->where('job.result.expense', 0)
            ->where('job.result.failed.0', fn (string $m): bool => str_contains($m, 'non hai il permesso di registrare spese')));

    $this->actingAs(($this->employee)(['accounting.income']));
    // Descrizione diversa: la riga d'entrata non è un doppione della prima importazione.
    $this->followingRedirects()->post('/gestionale/prima-nota/importa', ['file' => $upload(' bis'), 'apply' => true])
        ->assertInertia(fn (Assert $page) => $page->where('job.result.expense', 1)->where('job.result.income', 0)
            ->where('job.result.failed.0', fn (string $m): bool => str_contains($m, 'non hai il permesso di registrare entrate')));
});

it('manda i saldi dei conti solo a chi può vedere fondi e conti', function (): void {
    $this->actingAs(($this->employee)(['accounting.funds']));
    $this->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/PrimaNota')->where('balances', null)
        ->where('register', false)->where('canEdit', false)->where('canIncome', true)->where('canExpense', true)->where('rows', []));
    $this->get('/gestionale/conti')->assertForbidden();
    $this->get('/gestionale/rendiconto')->assertForbidden();

    $this->actingAs($this->owner);
    $this->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page->has('balances'));
});

it('rifiuta date fuori dall\'intervallo, troppi presenti e commissioni oltre il 100%', function (): void {
    $this->actingAs($this->owner);
    $cash = $this->orgContext()->run($this->org->id, fn (): string => Account::query()->firstOrFail()->id);

    foreach (['1999-12-31', now()->addYears(11)->toDateString()] as $date) {
        $this->post('/gestionale/prima-nota/incassi', ['date' => $date, 'account_id' => $cash, 'lines' => []])->assertSessionHasErrors('date');
        $this->post('/gestionale/prima-nota/spese', ['date' => $date, 'account_id' => $cash])->assertSessionHasErrors('date');
    }

    $present = array_map(static fn (): string => (string) Illuminate\Support\Str::uuid(), range(1, 1001));
    $this->post('/gestionale/attivita/'.Illuminate\Support\Str::uuid().'/presenze', ['date' => now()->toDateString(), 'present' => $present])->assertSessionHasErrors('present');

    $this->post("/gestionale/conti/{$cash}/commissione", ['fee_fixed' => '0', 'fee_percent' => '150'])->assertSessionHasErrors('fee_percent');
    $this->post("/gestionale/conti/{$cash}/commissione", ['fee_fixed' => '0', 'fee_percent' => '1,5'])->assertSessionHasNoErrors();
});

it('senza «Vedere fondi e conti» la Home non dice quanto c\'è nei conti né quali sono sotto zero', function (): void {
    $name = $this->orgContext()->run($this->org->id, fn (): string => Account::query()->firstOrFail()->name);
    $titles = static fn (mixed $items): array => collect($items)->pluck('title')->all();
    $cash = $this->orgContext()->run($this->org->id, fn (): string => Account::query()->firstOrFail()->id);
    $category = $this->orgContext()->run($this->org->id, fn () => Illuminate\Support\Facades\DB::table('app.categories')->where('kind', 'general_cost')->value('id'));
    $this->actingAs(($this->employee)([]))->post('/gestionale/prima-nota/spese', ['date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $category, 'amount' => '5,00', 'description' => 'Cancelleria'])->assertSessionHasNoErrors();

    $this->get('/gestionale')->assertInertia(fn (Assert $page) => $page->loadDeferredProps('cruscotto', fn (Assert $r) => $r
        ->where('stats.0.title', $name)->where('todo', fn ($t): bool => in_array("Il conto «{$name}» è sotto zero", $titles($t), true))));
    $this->actingAs(($this->employee)(['accounting.funds']))->get('/gestionale')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps('cruscotto', fn (Assert $r) => $r
            ->where('stats', [])->where('todo', fn ($t): bool => ! in_array("Il conto «{$name}» è sotto zero", $titles($t), true))->where('peopleCount', 0)));
});

it('chi non vede l\'anagrafica non ne vede in Home nemmeno il numero', function (): void {
    $members = app(OrgMembers::class);
    $owner = app(Memberships::class)->find($this->owner->id, $this->org->id) ?? throw new RuntimeException('manca');
    $role = $members->saveRole($this->org, null, 'Revisore', ['accounting.view'], $owner);
    $user = $members->invite($this->org, 'revisore@example.com', 'Rita Revisora', OrgRole::Custom, $owner, $role);
    User::query()->whereKey($user->id)->update(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
    $this->orgContext()->run($this->org->id, fn () => App\Modules\Soci\Models\Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']));

    $this->actingAs($user->fresh() ?? $user)->get('/gestionale')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps('cruscotto', fn (Assert $r) => $r
            ->where('peopleCount', null)->where('today', [])->where('todo', fn ($t): bool => ! str_contains((string) json_encode($t), 'soci'))->has('stats.0')));
});

it('ogni pagina con entrate, uscite e saldi chiede «Vedere fondi e conti», come nel plugin', function (): void {
    $pages = '#^gestionale/(conti|fondi|rendiconto|rendiconto-provvisorio|preventivo|report-di-gestione|registri-iva|legge-398|trasparenza|cinque-per-mille|partita-doppia|relazione-di-missione)(/|$)#';
    $seen = 0;
    $open = [];
    foreach (Illuminate\Support\Facades\Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true) || preg_match($pages, $route->uri()) !== 1) {
            continue;
        }
        $seen++;
        if (! in_array('can:accounting.funds', $route->gatherMiddleware(), true)) {
            $open[] = $route->uri();
        }
    }

    expect($seen)->toBeGreaterThan(12)->and($open)->toBe([]);
});

it('dopo una spesa l\'avviso del conto sotto zero dice il saldo solo a chi può vedere fondi e conti', function (): void {
    [$cash, $name, $category] = $this->orgContext()->run($this->org->id, fn (): array => [
        Account::query()->firstOrFail()->id, Account::query()->firstOrFail()->name, Illuminate\Support\Facades\DB::table('app.categories')->where('kind', 'general_cost')->value('id'),
    ]);
    $expense = ['date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $category, 'amount' => '5,00'];

    $this->actingAs(($this->employee)(['accounting.funds']))->post('/gestionale/prima-nota/spese', $expense)
        ->assertSessionHas('warning', "Il conto «{$name}» è sotto zero: controlla se manca un incasso.");
    $this->actingAs(($this->employee)([]))->post('/gestionale/prima-nota/spese', $expense)
        ->assertSessionHas('warning', "Il conto «{$name}» (-10,00 €) è sotto zero: controlla se manca un incasso.");
});

it('senza «Vedere fondi e conti» il registro è chiuso, ma incassi e spese si registrano', function (): void {
    [$cash, $income] = $this->orgContext()->run($this->org->id, fn (): array => [
        Account::query()->firstOrFail()->id, Illuminate\Support\Facades\DB::table('app.categories')->where('kind', 'membership')->value('id'),
    ]);
    $id = (string) Illuminate\Support\Str::uuid();
    $sale = ['date' => now()->toDateString(), 'account_id' => $cash, 'receipt' => false, 'lines' => [['category_id' => $income, 'amount' => '10,00']]];

    $this->actingAs(($this->employee)(['accounting.funds']))->post('/gestionale/prima-nota/incassi', $sale)->assertSessionHasNoErrors()->assertSessionHas('status');
    $this->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page->where('register', false)->where('rows', []));
    foreach (['/gestionale/prima-nota/esporta', '/gestionale/prima-nota/importa'] as $url) {
        $this->get($url)->assertForbidden();
    }
    foreach (['/gestionale/prima-nota/importa', '/gestionale/prima-nota/giroconti', "/gestionale/prima-nota/{$id}/storno", "/gestionale/ricevute/{$id}/sostitutiva", '/gestionale/conti', "/gestionale/conti/{$id}/verifica", "/gestionale/conti/{$id}/chiudi"] as $url) {
        $this->post($url)->assertForbidden();
    }

    // Chi non vede il registro e non può nemmeno registrare non ha niente da fare in questa pagina.
    $this->actingAs(($this->employee)(['accounting.funds', 'accounting.income', 'accounting.expense']))->get('/gestionale/prima-nota')->assertForbidden();
    $this->actingAs($this->owner)->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page->where('register', true)->has('rows', 1));
});
