<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

function operatorOf(OrgRole $role): array
{
    $org = test()->createOrg('Polisportiva Alfa');
    $user = test()->createUser($role->value.'@example.com', twoFactor: true);
    test()->addOperator($org, $user, $role);
    [$cash, $membership, $cost] = test()->orgContext()->run($org->id, fn () => [
        Account::query()->sole()->id,
        Category::query()->where('kind', 'membership')->sole()->id,
        Category::query()->where('kind', 'general_cost')->sole()->id,
    ]);

    return [$org, $user, $cash, $membership, $cost];
}

it('registra un incasso dal gestionale e lo mostra in prima nota con la ricevuta', function (): void {
    [$org, $user, $cash, $membership] = operatorOf(OrgRole::Operator);
    $year = now()->format('Y');

    $this->actingAs($user)->from('/gestionale/prima-nota')->post('/gestionale/prima-nota/incassi', [
        'date' => now()->toDateString(),
        'account_id' => $cash,
        'receipt' => true,
        'lines' => [['category_id' => $membership, 'amount' => '30,00', 'description' => 'Quota']],
    ])->assertRedirect('/gestionale/prima-nota')->assertSessionHas('status', "Incasso registrato: ricevuta n. 1/{$year}.");

    $this->get('/gestionale/prima-nota')->assertInertia(fn (Assert $page) => $page->component('Contabilita/PrimaNota')
        ->has('rows', 1)
        ->where('rows.0.amount', '30,00 €')
        ->where('rows.0.receipt', "1/{$year}")
        ->where("balances.{$cash}", '30,00 €')
        ->where('canEdit', true));
});

it('un secondo invio dello stesso modulo non registra un secondo movimento e dà lo stesso esito', function (): void {
    [$org, $user, $cash, $membership, $cost] = operatorOf(OrgRole::Operator);
    $token = (string) Illuminate\Support\Str::uuid();
    $income = ['submission' => $token, 'date' => now()->toDateString(), 'account_id' => $cash, 'receipt' => true, 'lines' => [['category_id' => $membership, 'amount' => '30,00']]];
    $count = fn (): int => $this->orgContext()->run($org->id, fn () => Transaction::query()->count());

    $this->actingAs($user)->post('/gestionale/prima-nota/incassi', $income)->assertSessionHas('status', 'Incasso registrato: ricevuta n. 1/'.now()->format('Y').'.');
    $this->post('/gestionale/prima-nota/incassi', $income)->assertSessionHasNoErrors()->assertSessionHas('status', 'Incasso registrato: ricevuta n. 1/'.now()->format('Y').'.');
    expect($count())->toBe(1);

    $expense = ['submission' => (string) Illuminate\Support\Str::uuid(), 'date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $cost, 'amount' => '5,00'];
    $this->post('/gestionale/prima-nota/spese', $expense)->assertSessionHas('status', 'Spesa registrata.');
    $this->post('/gestionale/prima-nota/spese', $expense)->assertSessionHasNoErrors()->assertSessionHas('status', 'Spesa registrata.');
    expect($count())->toBe(2);

    // Un invio che fallisce non brucia il gettone: dopo la correzione si può riprovare.
    $bad = ['submission' => (string) Illuminate\Support\Str::uuid(), 'date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $membership, 'amount' => '5,00'];
    $this->post('/gestionale/prima-nota/spese', $bad)->assertSessionHasErrors('ledger');
    $this->post('/gestionale/prima-nota/spese', ['category_id' => $cost] + $bad)->assertSessionHas('status', 'Spesa registrata.');
    expect($count())->toBe(3);
});

it('mostra gli errori della prima nota senza registrare nulla', function (): void {
    [$org, $user, $cash, $membership, $cost] = operatorOf(OrgRole::Operator);

    $this->actingAs($user)->post('/gestionale/prima-nota/incassi', [
        'date' => now()->toDateString(), 'account_id' => $cash,
        'lines' => [['category_id' => $cost, 'amount' => '10']],
    ])->assertSessionHasErrors(['ledger' => 'Riga 1: voce non valida per un incasso.']);

    $this->post('/gestionale/prima-nota/spese', [
        'date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $cost, 'amount' => 'dieci',
    ])->assertSessionHasErrors('amount');

    expect($this->orgContext()->run($org->id, fn () => Transaction::query()->count()))->toBe(0);
});

it('chiede il motivo per annullare', function (): void {
    [$org, $user, $cash, , $cost] = operatorOf(OrgRole::Operator);
    $this->actingAs($user)->post('/gestionale/prima-nota/spese', [
        'date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $cost, 'amount' => '12,50',
    ])->assertSessionHasNoErrors();
    $id = $this->orgContext()->run($org->id, fn () => Transaction::query()->sole()->id);

    $this->post("/gestionale/prima-nota/{$id}/storno", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/gestionale/prima-nota/{$id}/storno", ['reason' => 'Doppia'])->assertSessionHas('status', 'Movimento annullato.');

    expect($this->orgContext()->run($org->id, fn () => Transaction::query()->sole()->void_reason))->toBe('Doppia');
});

it('lascia al commercialista solo la lettura', function (): void {
    [$org, $user, $cash, $membership] = operatorOf(OrgRole::Accountant);
    $year = now()->format('Y');

    $this->actingAs($user);
    $this->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
    $this->get('/gestionale/conti')->assertOk();
    $this->get("/gestionale/rendiconto/{$year}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Rendiconto')->where('canClose', false));

    $this->post('/gestionale/prima-nota/incassi', ['date' => now()->toDateString(), 'account_id' => $cash, 'lines' => [['category_id' => $membership, 'amount' => '1']]])->assertForbidden();
    $this->post('/gestionale/conti', ['name' => 'X', 'type' => 'bank'])->assertForbidden();
    $this->post("/gestionale/esercizi/{$year}/chiudi")->assertForbidden();
});

it('fa chiudere l\'esercizio solo a titolare e amministratore', function (): void {
    [$org, $user] = operatorOf(OrgRole::Operator);
    $year = now()->format('Y');
    $this->actingAs($user)->post("/gestionale/esercizi/{$year}/chiudi")->assertForbidden();

    $admin = $this->createUser('admin@example.com', twoFactor: true);
    $this->addOperator($org, $admin, OrgRole::Admin);
    $this->actingAs($admin)->post("/gestionale/esercizi/{$year}/chiudi")->assertSessionHas('status', "Anno fiscale {$year} chiuso: rendiconto e libro soci definitivi.");
    $this->get("/gestionale/rendiconto/{$year}")->assertInertia(fn (Assert $page) => $page->where('statement.status', 'closed'));
    $this->post("/gestionale/esercizi/{$year}/riapri", ['reason' => 'Correzione'])->assertSessionHasErrors('confirm_year');
    $this->post("/gestionale/esercizi/{$year}/riapri", ['reason' => 'Correzione', 'confirm_year' => $year])->assertSessionHas('status', "Anno fiscale {$year} riaperto: rendiconto e libro soci tornano in bozza. Il motivo resta registrato.");
});

it('crea e chiude i conti dal gestionale', function (): void {
    [$org, $user] = operatorOf(OrgRole::Admin);

    $this->actingAs($user)->post('/gestionale/conti', ['name' => 'Conto corrente', 'type' => 'bank', 'opening' => '1.500,00'])->assertSessionHas('status', 'Conto creato.');
    $bank = $this->orgContext()->run($org->id, fn () => Account::query()->where('type', 'bank')->sole());

    $this->post("/gestionale/conti/{$bank->id}/chiudi")->assertSessionHasErrors(['ledger']);
    $this->get('/gestionale/conti')->assertInertia(fn (Assert $page) => $page->component('Contabilita/Conti')->has('accounts', 2)->where('accounts.1.balance', '1.500,00 €'));
});

it('i fogli della prima nota mostrano l\'errore del server dentro il foglio, per incasso, spesa e giroconto', function (): void {
    [$org, $user, $cash, $membership, $cost] = operatorOf(OrgRole::Operator);

    // L'errore del server arriva alla pagina come errore «ledger» (condiviso da Inertia con la prima nota).
    $this->actingAs($user)->from('/gestionale/prima-nota')->post('/gestionale/prima-nota/incassi', [
        'date' => now()->toDateString(), 'account_id' => $cash,
        'lines' => [['category_id' => $cost, 'amount' => '10']],
    ])->assertRedirect('/gestionale/prima-nota')->assertSessionHasErrors(['ledger' => 'Riga 1: voce non valida per un incasso.']);

    // E la pagina lo mostra in tutti e tre i fogli: niente segnaposto lasciati nel sorgente.
    $source = (string) file_get_contents(base_path('resources/js/pages/Contabilita/PrimaNota.vue'));
    expect($source)->not->toContain('E//FORM')
        ->and($source)->toContain('{{ sheetError(income) }}')
        ->and($source)->toContain('{{ sheetError(expense) }}')
        ->and($source)->toContain('{{ sheetError(transfer) }}');
});

it('un\'uscita che porta un conto sotto zero si registra e mostra solo un avviso', function (): void {
    [$org, $user, $cash, $membership, $cost] = operatorOf(OrgRole::Operator);
    $cashName = (string) $this->orgContext()->run($org->id, fn (): mixed => Account::query()->sole()->name);

    $this->actingAs($user)->post('/gestionale/prima-nota/incassi', ['date' => now()->toDateString(), 'account_id' => $cash, 'receipt' => false, 'lines' => [['category_id' => $membership, 'amount' => '4,00']]])
        ->assertSessionHasNoErrors()->assertSessionMissing('warning');
    $this->post('/gestionale/prima-nota/spese', ['date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $cost, 'amount' => '5,00'])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Spesa registrata.')
        ->assertSessionHas('warning', "Il conto «{$cashName}» (-1,00 €) è sotto zero: controlla se manca un incasso.");
    expect($this->orgContext()->run($org->id, fn (): int => Transaction::query()->count()))->toBe(2);

    // Finché resta sotto zero, la bacheca lo ricorda; un incasso lo riporta in pari e l'avviso sparisce.
    $this->get('/gestionale')->assertInertia(fn (Assert $page) => $page->loadDeferredProps('cruscotto', fn (Assert $reload) => $reload
        ->where('todo', fn ($todo) => collect($todo)->pluck('title')->contains("Il conto «{$cashName}» è sotto zero"))->etc()));
    $this->post('/gestionale/prima-nota/incassi', ['date' => now()->toDateString(), 'account_id' => $cash, 'receipt' => false, 'lines' => [['category_id' => $membership, 'amount' => '1,00']]])
        ->assertSessionMissing('warning');
});

it('la prima nota dice quali conti sono di cassa, per il calcolo del resto', function (): void {
    $org = $this->createOrg('APS Resto');
    $op = $this->createUser('resto@example.com', twoFactor: true);
    $this->addOperator($org, $op, OrgRole::Operator);
    $this->actingAs($op)->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('accounts', fn ($accounts): bool => collect($accounts)->contains(fn (array $a): bool => $a['cash'] === true)));
});
