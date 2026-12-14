<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

// Prima nota filtrata per persona (dal plugin). Dati inventati.

it('filtra i movimenti della persona, anche quelli pagati per altri; un id sconosciuto non filtra', function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $org = $this->createOrg('APS Prova');
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($org, $op, OrgRole::Operator);
    $ids = $this->orgContext()->run($org->id, function (): array {
        $mum = Person::create(['first_name' => 'Anna', 'last_name' => 'Bianchi'])->id;
        $kid = Person::create(['first_name' => 'Leo', 'last_name' => 'Bianchi'])->id;
        $other = Person::create(['first_name' => 'Ugo', 'last_name' => 'Verdi'])->id;
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
        $l = app(Ledger::class);
        $l->recordIncome(new Income('2027-01-10', $cash, [new IncomeLine($fee, 1000, 'Anna')], personId: $mum, receipt: false));
        $l->recordIncome(new Income('2027-01-11', $cash, [new IncomeLine($fee, 2000, 'Leo pagato da Anna')], personId: $kid, receipt: false, payerId: $mum));
        $l->recordIncome(new Income('2027-01-12', $cash, [new IncomeLine($fee, 3000, 'Ugo')], personId: $other, receipt: false));

        // Gli ultimi movimenti per la scheda: solo quelli a suo nome, dal più recente, senza gli stornati.
        $rows = $l->personRows($mum);
        expect($rows)->toHaveCount(1)->and($rows[0]['cents'])->toBe(1000)->and($rows[0]['type'])->toBe('income')->and($rows[0]['date'])->toBe('2027-01-10')
            ->and($l->personRows('non-uuid'))->toBe([]);
        $l->void($rows[0]['id'], 'Prova');
        expect($l->personRows($mum))->toBe([]);

        return ['mum' => $mum, 'kid' => $kid];
    });

    $this->actingAs($op)->get('/gestionale/prima-nota?anno=2027&persona='.$ids['mum'])->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('person', $ids['mum'])->where('personName', 'Anna Bianchi')->has('rows', 2));
    $this->actingAs($op)->get('/gestionale/prima-nota?anno=2027&persona='.$ids['kid'])->assertInertia(fn (Assert $page) => $page->has('rows', 1));
    $this->actingAs($op)->get('/gestionale/prima-nota?anno=2027&persona=00000000-0000-0000-0000-000000000000')->assertInertia(fn (Assert $page) => $page
        ->where('person', '')->has('rows', 3));
});
