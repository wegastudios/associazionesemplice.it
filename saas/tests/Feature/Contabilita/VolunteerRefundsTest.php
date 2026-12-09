<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Org\OrgFiscalRules;
use App\Modules\Soci\Models\Person;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Rimborsi spese dei volontari (passo E8a): limiti (di legge, impostabili dal 9/12/2026), stati, auto-approvazione, prima nota. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-31 10:00:00'));
    config(['saas.volunteer_refunds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Rho');
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

function refundVolunteer(string $email = 'marco@example.com', string $type = 'volunteer'): Person
{
    return Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => $type, 'email' => $email]);
}

function refundRow(string $id): stdClass
{
    $row = DB::table('app.volunteer_refunds')->where('id', $id)->first();
    expect($row)->not->toBeNull();

    return $row;
}

it('regole pure: limiti di legge, passaggi, data, auto-approvazione', function (): void {
    expect(RefundRules::DAY_LIMIT_CENTS)->toBe(1000)->and(RefundRules::MONTH_LIMIT_CENTS)->toBe(15000)->and(RefundRules::MAX_CENTS)->toBe(100000000)
        ->and(RefundRules::amountRefusal(RefundRules::SELFCERT, 600, 500, 500))->toContain('10 € al giorno')
        ->and(RefundRules::amountRefusal(RefundRules::SELFCERT, 1000, 0, 14500))->toContain('150 € al mese')
        ->and(RefundRules::amountRefusal(RefundRules::SELFCERT, 1000, 0, 14000))->toBeNull()
        ->and(RefundRules::amountRefusal(RefundRules::DOCUMENTED, 50000, 5000, 50000))->toBeNull()
        ->and(RefundRules::amountRefusal(RefundRules::DOCUMENTED, 0))->toBe('Indica l\'importo.')
        ->and(RefundRules::amountRefusal(RefundRules::DOCUMENTED, RefundRules::MAX_CENTS + 1))->toBe('Importo troppo alto.')
        ->and(RefundRules::canMove(RefundRules::REQUESTED, RefundRules::APPROVED))->toBeTrue()
        ->and(RefundRules::canMove(RefundRules::APPROVED, RefundRules::PAID))->toBeTrue()
        ->and(RefundRules::canMove(RefundRules::APPROVED, RefundRules::REQUESTED))->toBeFalse()
        ->and(RefundRules::canMove(RefundRules::APPROVED, RefundRules::CANCELLED))->toBeFalse()
        ->and(RefundRules::canMove(RefundRules::PAID, RefundRules::REJECTED))->toBeFalse()
        ->and(RefundRules::checkExpenseDate('2026-04-01', '2026-03-31'))->toBe('La data della spesa non può essere futura.')
        ->and(RefundRules::checkExpenseDate('2026-02-30', '2026-03-31'))->toBe('Indica la data della spesa.')
        ->and(RefundRules::checkExpenseDate('2026-03-31', '2026-03-31'))->toBeNull()
        ->and(RefundRules::kmAmount(120, 35))->toBe(4200)
        ->and(RefundRules::availableKinds(0))->not->toHaveKey(RefundRules::KM)
        ->and(RefundRules::selfApprovalBlocked(' Marco@Example.com', 'marco@example.com', false))->toBeTrue()
        ->and(RefundRules::selfApprovalBlocked('marco@example.com', 'marco@example.com', true))->toBeFalse()
        ->and(RefundRules::selfApprovalBlocked(null, 'marco@example.com', false))->toBeFalse()
        ->and(RefundRules::month('2026-02-14'))->toBe(['2026-02-01', '2026-02-28']);
});

it('autocertificazione: 10 € al giorno e 150 € al mese per persona, per data della spesa; documentate, rifiutate e annullate non contano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        $other = refundVolunteer('anna@example.com');

        $first = $s->request($p->id, RefundRules::SELFCERT, '2026-03-01', 'Spese di trasporto', '6,00', null, null);
        expect($first['number'])->toBe(1)
            ->and(fn () => $s->request($p->id, RefundRules::SELFCERT, '2026-03-01', 'Altre spese', '4,01', null, null))->toThrow(LedgerError::class, 'L\'autocertificazione vale fino a 10 € al giorno per volontario: con questa richiesta si supera il limite.');
        $s->request($p->id, RefundRules::SELFCERT, '2026-03-01', 'Altre spese', '4,00', null, null);
        // Un altro volontario ha il suo limite.
        $s->request($other->id, RefundRules::SELFCERT, '2026-03-01', 'Spese di trasporto', '10,00', null, null);
        // La spesa documentata non conta.
        $s->request($p->id, RefundRules::DOCUMENTED, '2026-03-01', 'Cancelleria', '45,00', null, UploadedFile::fake()->createWithContent('scontrino.pdf', '%PDF-1.4 scontrino'));

        for ($day = 2; $day <= 15; $day++) {
            $s->request($p->id, RefundRules::SELFCERT, sprintf('2026-03-%02d', $day), 'Spese del giorno', '10,00', null, null);
        }
        expect(fn () => $s->request($p->id, RefundRules::SELFCERT, '2026-03-20', 'Ancora', '0,01', null, null))->toThrow(LedgerError::class, '150 € al mese');
        // Il mese è quello della data della spesa: febbraio è libero.
        $s->request($p->id, RefundRules::SELFCERT, '2026-02-27', 'Spese di febbraio', '10,00', null, null);

        // Rifiutata o annullata non conta più.
        $s->reject($first['id'], 'Manca la delibera', 'segreteria@example.com');
        $s->request($p->id, RefundRules::SELFCERT, '2026-03-20', 'Dopo il rifiuto', '6,00', null, null);
        expect($s->selfcertTotals($p->id, '2026-03-01', null))->toBe([400, 15000]);
    });
});

it('all\'approvazione ricontrolla i limiti senza la richiesta stessa', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        $a = $s->request($p->id, RefundRules::SELFCERT, '2026-03-05', 'Prima', '6,00', null, null);
        $b = $s->request($p->id, RefundRules::SELFCERT, '2026-03-05', 'Seconda', '4,00', null, null);
        $s->approve($a['id'], 'segreteria@example.com');
        expect(refundRow($a['id'])->status)->toBe('approved');

        // Due richieste arrivate insieme (simulato): la seconda non si approva.
        DB::table('app.volunteer_refunds')->where('id', $b['id'])->update(['amount_cents' => 500]);
        expect(fn () => $s->approve($b['id'], 'segreteria@example.com'))->toThrow(LedgerError::class, '10 € al giorno')
            ->and(refundRow($b['id'])->status)->toBe('requested');
        DB::table('app.volunteer_refunds')->where('id', $b['id'])->update(['amount_cents' => 400]);
        $s->approve($b['id'], 'segreteria@example.com');
        expect(refundRow($b['id'])->status)->toBe('approved')->and(refundRow($b['id'])->decided_on)->toBe('2026-03-31');
    });
});

it('spesa documentata: il file è obbligatorio, cifrato, e ogni download va nel registro', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $id = $this->orgContext()->run($this->org->id, function (): string {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        expect(fn () => $s->request($p->id, RefundRules::DOCUMENTED, '2026-03-05', 'Cancelleria', '12,50', null, null))->toThrow(LedgerError::class, 'Allega lo scontrino o la fattura (PDF o foto).')
            ->and(fn () => $s->request($p->id, RefundRules::DOCUMENTED, '2026-03-05', 'Cancelleria', '12,50', null, UploadedFile::fake()->createWithContent('virus.exe', "MZ\x90\x00")))->toThrow(LedgerError::class, 'Il file deve essere un PDF')
            ->and(fn () => $s->request($p->id, RefundRules::DOCUMENTED, '2026-04-02', 'Cancelleria', '12,50', null, null))->toThrow(LedgerError::class, 'La data della spesa non può essere futura.')
            ->and(fn () => $s->request($p->id, RefundRules::DOCUMENTED, '2026-03-05', '   ', '12,50', null, null))->toThrow(LedgerError::class, 'Scrivi a cosa si riferisce la spesa.');
        $guest = refundVolunteer('ospite@example.com', 'guardian');
        expect(fn () => $s->request($guest->id, RefundRules::SELFCERT, '2026-03-05', 'Spese', '5,00', null, null))->toThrow(LedgerError::class, 'Il rimborso si chiede per un socio o un volontario.');

        $r = $s->request($p->id, RefundRules::DOCUMENTED, '2026-03-05', 'Cancelleria', '12,50', null,
            UploadedFile::fake()->createWithContent('scontrino Marco.pdf', '%PDF-1.4 scontrino della cancelleria'));
        $row = refundRow($r['id']);
        expect($row->amount_cents)->toBe(1250)->and($row->status)->toBe('requested')->and($row->file_path)->not->toBeNull()
            ->and(Storage::disk('org_files')->get((string) $row->file_path))->not->toContain('cancelleria')
            ->and(DB::table('app.volunteer_refunds')->count())->toBe(1)
            ->and(DB::table('audit.log')->where('action', 'refund.requested')->count())->toBe(1);

        return $r['id'];
    });

    $this->actingAs($op)->get("/gestionale/rimborsi/{$id}/file")->assertOk();
    expect($this->orgContext()->run($this->org->id, fn (): int => DB::table('audit.log')->where('action', 'refund.file_read')->count()))->toBe(1);
});

it('chilometrico: km × tariffa, rifiutato senza tariffa', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        expect(fn () => $s->request($p->id, RefundRules::KM, '2026-03-05', 'Trasferta', null, 120, null))->toThrow(LedgerError::class, 'Tipo di rimborso non valido.');
        $s->saveSettings(35, false);
        expect(fn () => $s->request($p->id, RefundRules::KM, '2026-03-05', 'Trasferta', null, null, null))->toThrow(LedgerError::class, 'Indica i chilometri percorsi.');
        $r = $s->request($p->id, RefundRules::KM, '2026-03-05', 'Trasferta a Milano', '999,00', 120, null);
        expect(refundRow($r['id'])->amount_cents)->toBe(4200)->and(refundRow($r['id'])->km)->toBe(120)
            ->and($s->kmRate())->toBe(35);
    });
});

it('passaggi di stato: rifiuto col motivo, annullamento solo da approvare, messaggi del plugin', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        $a = $s->request($p->id, RefundRules::SELFCERT, '2026-03-05', 'Prima', '5,00', null, null);
        $b = $s->request($p->id, RefundRules::SELFCERT, '2026-03-06', 'Seconda', '5,00', null, null);
        $c = $s->request($p->id, RefundRules::SELFCERT, '2026-03-07', 'Terza', '5,00', null, null);

        expect(fn () => $s->reject($a['id'], '  ', null))->toThrow(LedgerError::class, 'Scrivi il motivo del rifiuto.');
        $s->reject($a['id'], 'Spesa non deliberata', null);
        expect(refundRow($a['id'])->status)->toBe('rejected')->and(refundRow($a['id'])->reject_reason)->toBe('Spesa non deliberata')
            ->and(fn () => $s->approve($a['id'], null))->toThrow(LedgerError::class, 'Questa operazione non è possibile: la richiesta è «rifiutato».');

        expect(fn () => $s->cancel($b['id'], refundVolunteer('altro@example.com')->id))->toThrow(LedgerError::class, 'Puoi ritirare solo le tue richieste.');
        $s->cancel($b['id']);
        expect(refundRow($b['id'])->status)->toBe('cancelled')
            ->and(fn () => $s->cancel($b['id']))->toThrow(LedgerError::class, 'la richiesta è «annullato».');

        $s->approve($c['id'], null);
        expect(fn () => $s->cancel($c['id']))->toThrow(LedgerError::class, 'la richiesta è «approvato, da pagare».');
        $s->reject($c['id'], 'Ripensamento', null); // approvato → rifiutato è ammesso
        expect(refundRow($c['id'])->status)->toBe('rejected')
            ->and($s->counts())->toBe(['requested' => 0, 'approved' => 0, 'rejected' => 2, 'paid' => 0, 'cancelled' => 1]);
    });
});

it('chi ha la stessa email del volontario non approva, non rifiuta e non paga, salvo l\'opzione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        $r = $s->request($p->id, RefundRules::SELFCERT, '2026-03-05', 'Spese', '5,00', null, null);
        expect(fn () => $s->approve($r['id'], 'MARCO@example.com '))->toThrow(LedgerError::class, RefundRules::SELF_BLOCKED)
            ->and(fn () => $s->reject($r['id'], 'No', 'marco@example.com'))->toThrow(LedgerError::class, 'a tuo nome')
            ->and(refundRow($r['id'])->status)->toBe('requested');

        $s->saveSettings(0, true);
        $s->approve($r['id'], 'marco@example.com');
        expect(refundRow($r['id'])->status)->toBe('approved');

        $s->saveSettings(0, false);
        expect(fn () => $s->pay($r['id'], Account::query()->sole()->id, '2026-03-31', 'marco@example.com'))->toThrow(LedgerError::class, 'a tuo nome');
    });
});

it('pagare registra l\'uscita «Rimborso spese socio/volontario»; stornarla in prima nota riporta il rimborso da pagare', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        $cash = Account::query()->sole()->id;
        $s->request($p->id, RefundRules::SELFCERT, '2026-03-04', 'Prima', '3,00', null, null);
        $r = $s->request($p->id, RefundRules::SELFCERT, '2026-03-05', 'Spese di trasporto', '8,00', null, null);
        expect(fn () => $s->pay($r['id'], $cash, '2026-03-31', null))->toThrow(LedgerError::class, '«da approvare»');
        $s->approve($r['id'], 'segreteria@example.com');
        expect(fn () => $s->pay($r['id'], $cash, '2026-04-01', null))->toThrow(LedgerError::class, 'La data del pagamento non può essere futura.');

        $tx = $s->pay($r['id'], $cash, '2026-03-30', 'segreteria@example.com');
        $t = DB::table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')->where('t.id', $tx)
            ->first(['t.type', 't.amount_cents', 't.person_id', 't.description', 't.document_ref', 't.tx_date', 'c.kind']);
        expect($t->type)->toBe('expense')->and($t->amount_cents)->toBe(800)->and($t->person_id)->toBe($p->id)->and($t->kind)->toBe('member_reimbursement')
            ->and($t->description)->toBe('Rimborso n. 2: Spese di trasporto')->and($t->document_ref)->toBe('RIMB-2')->and(substr((string) $t->tx_date, 0, 10))->toBe('2026-03-30');
        $row = refundRow($r['id']);
        expect($row->status)->toBe('paid')->and($row->tx_id)->toBe($tx)->and($row->paid_on)->toBe('2026-03-30')->and($row->account_id)->toBe($cash)
            ->and(fn () => $s->pay($r['id'], $cash, '2026-03-31', null))->toThrow(LedgerError::class, '«pagato»');

        app(Ledger::class)->void($tx, 'Registrato due volte');
        $row = refundRow($r['id']);
        expect($row->status)->toBe('approved')->and($row->tx_id)->toBeNull()->and($row->paid_on)->toBeNull()->and($row->paid_by)->toBeNull()
            ->and(DB::table('audit.log')->where('action', 'refund.unpaid')->count())->toBe(1);

        // Si può pagare di nuovo.
        $again = $s->pay($r['id'], $cash, '2026-03-31', null);
        expect(refundRow($r['id'])->tx_id)->toBe($again)->and($again)->not->toBe($tx);
    });
});

it('la pagina: elenco, scheda, richiesta, approvazione, pagamento ed esportazione dalla segreteria', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    [$person, $cash] = $this->orgContext()->run($this->org->id, fn (): array => [refundVolunteer()->id, Account::query()->sole()->id]);

    $this->actingAs($op)->get('/gestionale/rimborsi')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Rimborsi')
        ->where('rows', [])->where('canManage', true)->where('canPay', true)->where('detail', null));

    $this->actingAs($op)->post('/gestionale/rimborsi', ['person_id' => $person, 'kind' => 'selfcert', 'expense_date' => '2026-03-05', 'description' => 'Spese di trasporto', 'amount' => '7,50'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $id = (string) $this->orgContext()->run($this->org->id, fn (): mixed => DB::table('app.volunteer_refunds')->value('id'));
    $this->actingAs($op)->get("/gestionale/rimborsi/{$id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('detail.number', 1)->where('detail.status', 'requested')->where('detail.amount', '7,50 €')->etc());
    $this->actingAs($op)->post("/gestionale/rimborsi/{$id}/approva")->assertSessionHasNoErrors();
    $this->actingAs($op)->post("/gestionale/rimborsi/{$id}/paga", ['account_id' => $cash, 'paid_on' => '2026-03-31'])->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->org->id, fn (): mixed => DB::table('app.volunteer_refunds')->value('status')))->toBe('paid');
    // In prima nota il movimento del pagamento rimanda al rimborso (lo scontrino sta lì).
    $this->actingAs($op)->get('/gestionale/prima-nota?anno=2026')->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows', fn ($rows): bool => collect($rows)->contains(fn ($r): bool => ($r['refund'] ?? null) === ['id' => $id, 'number' => 1, 'has_file' => false]))->etc());

    $csv = $this->actingAs($op)->get('/gestionale/rimborsi/esporta')->assertOk()->getContent();
    expect($csv)->toContain('N.;Volontario;"Data spesa";Tipo;Descrizione;Km;Importo;Stato;"Pagato il";"Movimento di prima nota"')
        ->toContain('Marco Bianchi')->toContain('Pagato')
        ->and($this->orgContext()->run($this->org->id, fn (): int => DB::table('audit.log')->where('action', 'refund.exported')->count()))->toBe(1);

    $this->actingAs($op)->post('/gestionale/rimborsi/impostazioni', ['km_rate' => '0,35', 'self_approve' => true])->assertSessionHasNoErrors();
    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(VolunteerRefundService::class)->kmRate())->toBe(35)->and(app(VolunteerRefundService::class)->selfApprovalAllowed())->toBeTrue();
    });
});

it('il commercialista vede la pagina ma non decide né paga', function (): void {
    $acc = $this->createUser('studio@example.com', twoFactor: true);
    $this->addOperator($this->org, $acc, OrgRole::Accountant);
    $id = $this->orgContext()->run($this->org->id, fn (): string => app(VolunteerRefundService::class)->request(refundVolunteer()->id, RefundRules::SELFCERT, '2026-03-05', 'Spese', '5,00', null, null)['id']);

    $this->actingAs($acc)->get('/gestionale/rimborsi')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false)->etc());
    $this->actingAs($acc)->post("/gestionale/rimborsi/{$id}/approva")->assertForbidden();
    $this->actingAs($acc)->get('/gestionale/rimborsi/esporta')->assertForbidden();
});

it('con l\'interruttore spento le pagine non ci sono', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->actingAs($op)->get('/gestionale/rimborsi')->assertOk();
    config(['saas.volunteer_refunds.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/rimborsi')->assertNotFound();
    $this->actingAs($op)->get('/gestionale/rimborsi/esporta')->assertNotFound();
    $this->actingAs($op)->post('/gestionale/rimborsi', ['person_id' => '0190e5d4-0000-7000-8000-000000000000'])->assertNotFound();
});

it('regole fiscali: i limiti dell\'autocertificazione dell\'ente valgono dal giorno indicato, per data della spesa', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $p = refundVolunteer();
        expect($s->selfcertLimits('2026-03-01'))->toBe(['dayLimit' => 1000, 'monthLimit' => 15000]);

        config(['saas.fiscal_rules.enabled' => true]);
        app(OrgFiscalRules::class)->set(ContabilitaFiscalRules::REFUND_DAY_LIMIT, 1250, '2026-03-15');
        expect(fn () => $s->request($p->id, RefundRules::SELFCERT, '2026-03-14', 'Prima della regola', '12,00', null, null))->toThrow(LedgerError::class, 'fino a 10 € al giorno')
            ->and(fn () => $s->request($p->id, RefundRules::SELFCERT, '2026-03-16', 'Troppo', '12,51', null, null))->toThrow(LedgerError::class, 'fino a 12,50 € al giorno');
        $s->request($p->id, RefundRules::SELFCERT, '2026-03-16', 'Dopo la regola', '12,50', null, null);
        expect(DB::table('app.volunteer_refunds')->count())->toBe(1);
    });
});
