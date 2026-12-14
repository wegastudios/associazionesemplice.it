<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

// Attestazione annuale dei versamenti (dal plugin). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $this->org = $this->createOrg('APS Prova');
});

/** @return array{mum: string, kid: string} */
function statementLedger(): array
{
    $mum = Person::create(['first_name' => 'Anna', 'last_name' => 'Bianchi', 'tax_code' => 'BNCNNA80A41H501X', 'birth_date' => '1980-01-01'])->id;
    $kid = Person::create(['first_name' => 'Leo', 'last_name' => 'Bianchi', 'birth_date' => '2016-01-01'])->id;
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $l = app(Ledger::class);
    $l->recordIncome(new Income('2026-01-15', $cash, [new IncomeLine($cat(CategoryKind::Membership), 3000, 'Quota 2026')], personId: $mum, receipt: false));
    $l->recordIncome(new Income('2026-03-01', $cash, [new IncomeLine($cat(CategoryKind::ActivityFee), 12000, 'Corso di nuoto')], personId: $kid, receipt: false, payerId: $mum));
    $l->recordIncome(new Income('2026-12-20', $cash, [new IncomeLine($cat(CategoryKind::Donation), 5000, 'Erogazione liberale')], personId: $mum, receipt: false));
    $void = $l->recordIncome(new Income('2026-05-01', $cash, [new IncomeLine($cat(CategoryKind::ActivityFee), 9900, 'Annullato')], personId: $mum, receipt: false))['transactions'][0];
    DB::table('app.transactions')->where('id', $void)->update(['voided_at' => now(), 'void_reason' => 'Prova']);
    $l->recordIncome(new Income('2027-01-10', $cash, [new IncomeLine($cat(CategoryKind::Membership), 3000, 'Quota 2027')], personId: $mum, receipt: false));

    return ['mum' => $mum, 'kid' => $kid];
}

it('riepiloga i versamenti dell\'anno solare per gruppo, anche quelli pagati per i figli', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        ['mum' => $mum, 'kid' => $kid] = statementLedger();
        $s = app(AnnualStatements::class);
        expect($s->years($mum))->toBe([2027, 2026])->and($s->years($kid))->toBe([])->and($s->years('x'))->toBe([]);

        $out = $s->pdf($mum, 2026);
        expect($out['total'])->toBe(20000)->and($out['filename'])->toBe('attestazione-2026-bianchi.pdf')
            ->and($out['pdf'])->toStartWith('%PDF-1.4')->toContain('APS Prova')->toContain('ATTESTAZIONE DEI VERSAMENTI')
            ->toContain('Anna Bianchi (C.F. BNCNNA80A41H501X)')->toContain('Corso di nuoto, per Leo Bianchi')
            ->toContain('Quote associative')->toContain('Contributi per attivit')->toContain('Erogazioni liberali')->toContain('200,00')
            ->not->toContain('Annullato')->not->toContain('Quota 2027');

        expect(fn () => $s->pdf($kid, 2026))->toThrow(LedgerError::class, 'Nessun versamento nel 2026')
            ->and(fn () => $s->pdf('00000000-0000-0000-0000-000000000000', 2026))->toThrow(LedgerError::class, 'Persona non trovata');
    });
});

it('la segreteria la scarica dalla rotta, che finisce nel registro', function (): void {
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $ids = $this->orgContext()->run($this->org->id, static fn (): array => statementLedger());

    $this->actingAs($op)->get("/gestionale/persone/{$ids['mum']}/attestazione/2026.pdf")->assertOk()
        ->assertHeader('content-type', 'application/pdf')->assertHeader('cache-control', 'no-store, private');
    $this->actingAs($op)->get("/gestionale/persone/{$ids['kid']}/attestazione/2026.pdf")->assertNotFound();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('audit.log')->where('action', 'receipt.annual_statement')->count())->toBe(1));
});
