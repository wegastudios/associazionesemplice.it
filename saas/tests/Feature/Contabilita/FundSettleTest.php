<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

// Liquidazione di un fondo e pagina «Fondi per i rimborsi» (passo E3). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Rho');
});

it('liquidare: uscita «Rimborso spese socio/volontario» di tutto il saldo, voce di liquidazione, fondo chiuso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => 'volunteer', 'email' => 'marco@example.com']);
        $id = $funds->create('Rimborso Marco — Gita', null, $marco->id, 2500, '2026-03-10');
        $cash = Account::query()->sole()->id;

        expect(fn () => $funds->settle($id, $cash, null, '2026-03-10', false, null))->toThrow(LedgerError::class, 'Conferma')
            ->and(fn () => $funds->settle($id, $cash, null, '2026-03-10', true, 'MARCO@example.com'))->toThrow(LedgerError::class, 'a tuo nome');
        expect($funds->settle($id, $cash, null, '2026-03-10', true, 'altro@example.com'))->toBe(2500)
            ->and(DB::table('app.audit_log')->where('action', 'fund.settled')->value('details'))->toContain('marco@example.com');
        $tx = DB::table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')->where('t.type', 'expense')->first(['t.amount_cents', 't.person_id', 't.description', 'c.kind']);
        expect($tx->amount_cents)->toBe(2500)->and($tx->person_id)->toBe($marco->id)->and($tx->kind)->toBe('member_reimbursement')
            ->and($tx->description)->toBe('Rimborso Marco — Gita (fondo estinto)')
            ->and($funds->balance($id))->toBe(0)->and($funds->get($id)['closed_at'])->not->toBeNull()
            ->and(fn () => $funds->settle($id, $cash, null, '2026-03-10', true, null))->toThrow(LedgerError::class, 'già chiuso');
    });
});

it('un fondo a zero si chiude senza uscita', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $id = $funds->create('Raccolta', null, null, 0, null);
        expect($funds->settle($id, Account::query()->sole()->id, null, '2026-03-10', false, null))->toBe(0)
            ->and(DB::table('app.transactions')->where('type', 'expense')->count())->toBe(0);
    });
});

it('la pagina c\'è solo con i fondi accesi', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->actingAs($op)->get('/gestionale/fondi')->assertOk();
    config(['saas.funds.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/fondi')->assertNotFound();
});
