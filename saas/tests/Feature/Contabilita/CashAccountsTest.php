<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Models\Account;

/* Conti per l'incasso sul posto (dal plugin): cassa contanti e POS aperti, le casse per prime. Dati inventati. */

it('elenca cassa e POS aperti, le casse contanti per prime', function (): void {
    $org = $this->createOrg('APS Prova');
    $this->orgContext()->enter($org->id);
    $cash = Account::query()->where('type', 'cash')->sole();
    $pos = Account::create(['name' => 'POS banca', 'type' => 'pos', 'sort_order' => -5]);
    Account::create(['name' => 'Banca', 'type' => 'bank']);
    $cassa2 = Account::create(['name' => 'Cassa eventi', 'type' => 'cash', 'sort_order' => 50]);
    $closed = Account::create(['name' => 'POS vecchio', 'type' => 'pos']);
    $closed->forceFill(['closed_at' => now()])->save();

    expect(app(Ledger::class)->cashAccounts())->toBe([
        ['id' => $cash->id, 'name' => $cash->name, 'kind' => 'cash'],
        ['id' => $cassa2->id, 'name' => 'Cassa eventi', 'kind' => 'cash'],
        ['id' => $pos->id, 'name' => 'POS banca', 'kind' => 'pos'],
    ]);
});
