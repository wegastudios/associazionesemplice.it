<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Contabilita\Demo\DemoVolunteerRefunds;
use App\Modules\Contabilita\Export\RefundsDataExport;
use App\Modules\Contabilita\Home\RefundsHome;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Refunds\RefundMail;
use App\Modules\Contabilita\Refunds\RefundNotices;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\GuardianService;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Rimborsi spese dei volontari, passo E8b: area soci, email, Bacheca, esportazione completa, demo. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-31 10:00:00'));
    config(['saas.volunteer_refunds.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Gamma');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->giulia, $this->paolo, $this->sara] = $this->orgContext()->run($this->org->id, function (): array {
        app(OrgSettings::class)->set('ente.email', 'segreteria@gamma.example');
        app(OrgSettings::class)->set('ente.phone', '06 7654321');

        return [
            Person::create(['first_name' => 'Giulia', 'last_name' => 'Neri', 'type' => 'volunteer', 'email' => 'giulia@example.com']),
            Person::create(['first_name' => 'Paolo', 'last_name' => 'Gialli', 'type' => 'ordinary', 'email' => 'paolo@example.com']),
            Person::create(['first_name' => 'Sara', 'last_name' => 'Blu', 'type' => 'volunteer', 'email' => 'sara@example.com']),
        ];
    });
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

/** Entra nell'area soci con il link preparato dalla segreteria e restituisce il cookie della sessione. */
function refundsMemberCookie(object $test, string $personId): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$personId}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    $cookie = (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
    // Da qui in poi agisce solo il socio: nessun operatore collegato (come sull'indirizzo dell'area soci).
    auth()->forgetGuards();

    return $cookie;
}

function refundsAdmin(object $test): Operator
{
    return new Operator('00000000-0000-7000-8000-000000000001', $test->org->id, $test->org->name, OrgRole::Admin);
}

it('la sezione c\'è solo per i volontari e solo con l\'interruttore acceso', function (): void {
    $giulia = refundsMemberCookie($this, $this->giulia->id);
    $paolo = refundsMemberCookie($this, $this->paolo->id);

    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host.'/area')->assertOk()->assertInertia(fn (Assert $page) => $page->where('member.refunds', true));
    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host.'/area/rimborsi')->assertOk()->assertInertia(fn (Assert $page) => $page->component('AreaSoci/Rimborsi')
        ->where('allowed', true)->where('rows', [])->where('kmRate', null)->where('kinds', [
            ['value' => 'documented', 'label' => 'Spesa documentata (scontrino o fattura)'],
            ['value' => 'selfcert', 'label' => 'Autocertificazione (fino a 10 € al giorno e 150 € al mese)'],
        ]));

    // Un socio ordinario non vede la voce e non può chiedere.
    $this->withUnencryptedCookie('as_socio', $paolo)->get($this->host.'/area')->assertOk()->assertInertia(fn (Assert $page) => $page->where('member.refunds', false));
    $this->withUnencryptedCookie('as_socio', $paolo)->get($this->host.'/area/rimborsi')->assertOk()->assertInertia(fn (Assert $page) => $page->where('allowed', false)
        ->where('refusal', 'I rimborsi spese sono riservati ai volontari: per le altre spese rivolgiti alla segreteria.')->where('rows', []));
    $this->withUnencryptedCookie('as_socio', $paolo)->post($this->host.'/area/rimborsi', ['kind' => 'selfcert', 'expense_date' => '2026-03-30', 'description' => 'Spese', 'amount' => '5,00'])
        ->assertSessionHasErrors(['refund' => 'I rimborsi spese sono riservati ai volontari: per le altre spese rivolgiti alla segreteria.']);

    // Interruttore spento: niente voce, niente pagina.
    config(['saas.volunteer_refunds.enabled' => false]);
    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host.'/area')->assertOk()->assertInertia(fn (Assert $page) => $page->where('member.refunds', false));
    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host.'/area/rimborsi')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host.'/area/rimborsi', ['kind' => 'selfcert'])->assertNotFound();
    expect($this->orgContext()->run($this->org->id, fn (): int => DB::table('app.volunteer_refunds')->count()))->toBe(0);
});

it('il volontario chiede un rimborso e lo ritira; non ritira quelli degli altri', function (): void {
    $giulia = refundsMemberCookie($this, $this->giulia->id);
    $this->orgContext()->run($this->org->id, fn () => app(VolunteerRefundService::class)->saveSettings(30, false));
    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host.'/area/rimborsi')->assertInertia(fn (Assert $page) => $page->where('kmRate', '0,30 €')->has('kinds', 3));

    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host.'/area/rimborsi', ['kind' => 'selfcert', 'expense_date' => '2026-03-30', 'description' => 'Spese di trasporto', 'amount' => '8,00'])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Richiesta inviata. La segreteria la esamina e ti avvisa per email.');
    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host.'/area/rimborsi', ['kind' => 'selfcert', 'expense_date' => '2026-03-30', 'description' => 'Altro', 'amount' => '2,01'])
        ->assertSessionHasErrors(['refund' => 'L\'autocertificazione vale fino a 10 € al giorno per volontario: con questa richiesta si supera il limite.']);
    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host.'/area/rimborsi', ['kind' => 'documented', 'expense_date' => '2026-03-30', 'description' => 'Cancelleria', 'amount' => '12,00'])
        ->assertSessionHasErrors(['refund' => 'Allega lo scontrino o la fattura (PDF o foto).']);
    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host.'/area/rimborsi', ['kind' => 'km', 'expense_date' => '2026-03-29', 'description' => 'Trasferta', 'km' => 40])
        ->assertSessionHasNoErrors();

    [$mine, $saraRefund] = $this->orgContext()->run($this->org->id, function (): array {
        $row = DB::table('app.volunteer_refunds')->where('kind', 'selfcert')->first(['id', 'person_id', 'amount_cents', 'status', 'requested_by']);
        expect($row->person_id)->toBe($this->giulia->id)->and($row->amount_cents)->toBe(800)->and($row->status)->toBe('requested')->and($row->requested_by)->toBeNull()
            ->and(DB::table('app.volunteer_refunds')->where('kind', 'km')->value('amount_cents'))->toBe(1200)
            ->and(DB::table('audit.log')->where('action', 'refund.requested')->where('actor_type', 'member')->where('actor_id', $this->giulia->id)->count())->toBe(2);

        return [$row->id, app(VolunteerRefundService::class)->request($this->sara->id, RefundRules::SELFCERT, '2026-03-30', 'Spese di Sara', '5,00', null, null)['id']];
    });

    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host.'/area/rimborsi')->assertInertia(fn (Assert $page) => $page->has('rows', 2)
        ->where('rows.1.description', 'Spese di trasporto')->where('rows.1.amount', '8,00 €')->where('rows.1.date', '30/03/2026')->where('rows.1.status_label', 'Da approvare')->where('rows.1.can_withdraw', true));

    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host."/area/rimborsi/{$saraRefund}/ritira")->assertSessionHasErrors(['refund' => 'Puoi ritirare solo le tue richieste.']);
    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host."/area/rimborsi/{$mine}/ritira")->assertSessionHasNoErrors()->assertSessionHas('status', 'Richiesta ritirata.');
    $this->withUnencryptedCookie('as_socio', $giulia)->post($this->host."/area/rimborsi/{$mine}/ritira")->assertSessionHasErrors(['refund' => 'Questa operazione non è possibile: la richiesta è «annullato».']);
    $this->orgContext()->run($this->org->id, function () use ($mine, $saraRefund): void {
        expect(DB::table('app.volunteer_refunds')->where('id', $mine)->value('status'))->toBe('cancelled')
            ->and(DB::table('app.volunteer_refunds')->where('id', $saraRefund)->value('status'))->toBe('requested');
    });
});

it('il volontario scarica solo il proprio giustificativo', function (): void {
    [$giuliaRefund, $saraRefund] = $this->orgContext()->run($this->org->id, fn (): array => [
        app(VolunteerRefundService::class)->request($this->giulia->id, RefundRules::DOCUMENTED, '2026-03-20', 'Cancelleria', '12,00', null, UploadedFile::fake()->createWithContent('scontrino.pdf', '%PDF-1.4 scontrino di Giulia'))['id'],
        app(VolunteerRefundService::class)->request($this->sara->id, RefundRules::DOCUMENTED, '2026-03-20', 'Biglietti', '9,00', null, UploadedFile::fake()->createWithContent('biglietti.pdf', '%PDF-1.4 biglietti di Sara'))['id'],
    ]);
    $giulia = refundsMemberCookie($this, $this->giulia->id);

    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host."/area/rimborsi/{$giuliaRefund}/file")->assertOk();
    $this->withUnencryptedCookie('as_socio', $giulia)->get($this->host."/area/rimborsi/{$saraRefund}/file")->assertNotFound();
    expect($this->orgContext()->run($this->org->id, fn (): int => DB::table('audit.log')->where('action', 'refund.file_read')->count()))->toBe(1);
});

it('email al volontario all\'approvazione, al rifiuto e al pagamento, una volta per tipo', function (): void {
    Notification::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $a = $s->request($this->giulia->id, RefundRules::SELFCERT, '2026-03-05', 'Spese di trasporto', '8,00', null, null)['id'];
        $b = $s->request($this->giulia->id, RefundRules::SELFCERT, '2026-03-06', 'Merenda della gara', '4,00', null, null)['id'];

        $s->approve($a, 'segreteria@example.com');
        Notification::assertSentOnDemand(RefundMail::class, fn (RefundMail $n, array $c, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'giulia@example.com'
            && $n->subject === 'Rimborso approvato' && $n->greeting === 'Ciao Giulia,'
            && $n->body === 'la tua richiesta di rimborso «Spese di trasporto» del 05/03/2026, 8,00 € è stata approvata. La segreteria ti pagherà il rimborso.');

        $s->pay($a, Account::query()->sole()->id, '2026-03-30', 'segreteria@example.com');
        Notification::assertSentOnDemand(RefundMail::class, fn (RefundMail $n): bool => $n->subject === 'Rimborso pagato'
            && $n->body === 'il rimborso «Spese di trasporto» del 05/03/2026, 8,00 € è stato pagato il 30/03/2026.');

        $s->reject($b, 'Spesa non deliberata', 'segreteria@example.com');
        Notification::assertSentOnDemand(RefundMail::class, fn (RefundMail $n): bool => $n->subject === 'Rimborso rifiutato'
            && $n->body === 'la tua richiesta di rimborso «Merenda della gara» del 06/03/2026, 4,00 € è stata rifiutata. Motivo: Spesa non deliberata');
        Notification::assertSentOnDemandTimes(RefundMail::class, 3);

        // Una sola volta per tipo e richiesta: un secondo invio dello stesso tipo non parte.
        expect(app(RefundNotices::class)->send(RefundNotices::APPROVED, $a, $this->giulia->id, 'Rimborso approvato', 'di nuovo'))->toBeFalse()
            ->and(DB::table('app.reminders')->where('person_id', $this->giulia->id)->where('kind', 'like', 'refund_%')->count())->toBe(3);
        Notification::assertSentOnDemandTimes(RefundMail::class, 3);
    });
});

it('per un minore l\'email va al genitore o tutore; a una persona anonimizzata nessuna email', function (): void {
    Notification::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $parent = Person::create(['first_name' => 'Laura', 'last_name' => 'Verdi', 'email' => 'laura@example.com', 'birth_date' => '1980-05-05']);
        $minor = Person::create(['first_name' => 'Tommaso', 'last_name' => 'Verdi', 'type' => 'volunteer', 'email' => 'tommaso@example.com', 'birth_date' => '2010-06-01']);
        app(GuardianService::class)->link($minor->id, $parent->id);

        $r = $s->request($minor->id, RefundRules::SELFCERT, '2026-03-05', 'Spese', '3,00', null, null)['id'];
        $s->approve($r, null);
        Notification::assertSentOnDemand(RefundMail::class, fn (RefundMail $n, array $c, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'laura@example.com' && $n->greeting === 'Ciao Laura,');
        Notification::assertSentOnDemandTimes(RefundMail::class, 1);

        $other = $s->request($this->sara->id, RefundRules::SELFCERT, '2026-03-05', 'Spese', '3,00', null, null)['id'];
        DB::table('app.people')->where('id', $this->sara->id)->update(['anonymized_at' => now()]);
        $s->approve($other, null);
        Notification::assertSentOnDemandTimes(RefundMail::class, 1);
    });
});

it('la Bacheca conta le richieste da approvare e da pagare, per chi emette rimborsi e con l\'interruttore acceso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(VolunteerRefundService::class);
        $home = app(RefundsHome::class);
        expect($home->items(refundsAdmin($this)))->toBe([]);

        $s->request($this->giulia->id, RefundRules::SELFCERT, '2026-03-05', 'Prima', '3,00', null, null);
        $s->request($this->giulia->id, RefundRules::SELFCERT, '2026-03-06', 'Seconda', '3,00', null, null);
        $s->approve($s->request($this->sara->id, RefundRules::SELFCERT, '2026-03-06', 'Terza', '3,00', null, null)['id'], null);

        $items = array_map(static fn ($i): array => $i->toArray(), $home->items(refundsAdmin($this)));
        expect($items)->toHaveCount(1)
            ->and($items[0]['title'])->toBe('Rimborsi ai volontari: 2 da approvare e 1 da pagare.')
            ->and($items[0]['detail'])->toBe('Apri i rimborsi')->and($items[0]['href'])->toBe('/gestionale/rimborsi')
            ->and($home->items(new Operator('00000000-0000-7000-8000-000000000002', $this->org->id, $this->org->name, OrgRole::Accountant)))->toBe([]);

        config(['saas.volunteer_refunds.enabled' => false]);
        expect($home->items(refundsAdmin($this)))->toBe([]);
    });
});

it('i rimborsi sono nell\'esportazione completa, anche con l\'interruttore spento se ci sono dati', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $export = app(RefundsDataExport::class);
        expect(array_keys($export->files(refundsAdmin($this))))->toBe(['rimborsi-volontari/rimborsi.csv']);
        config(['saas.volunteer_refunds.enabled' => false]);
        expect($export->files(refundsAdmin($this)))->toBe([]);

        config(['saas.volunteer_refunds.enabled' => true]);
        app(VolunteerRefundService::class)->request($this->giulia->id, RefundRules::SELFCERT, '2026-03-05', 'Spese di trasporto', '8,00', null, null);
        config(['saas.volunteer_refunds.enabled' => false]);
        $csv = $export->files(refundsAdmin($this))['rimborsi-volontari/rimborsi.csv'] ?? '';
        expect($csv)->toBeString()->toContain('N.;Volontario;"Data spesa";Tipo;Descrizione;Km;Importo;Stato;"Pagato il";"Movimento di prima nota"')
            ->toContain('Giulia Neri')->toContain('Da approvare');
    });
});

it('la demo ha un volontario con tre richieste: documentata approvata, autocertificazione da approvare, una pagata', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $seeder = app(DemoVolunteerRefunds::class);
        config(['saas.volunteer_refunds.enabled' => false]);
        $seeder->seed($this->org->id);
        expect(DB::table('app.volunteer_refunds')->count())->toBe(0);

        config(['saas.volunteer_refunds.enabled' => true]);
        $seeder->seed($this->org->id);
        $rows = DB::table('app.volunteer_refunds')->orderBy('number')->get(['person_id', 'kind', 'status', 'amount_cents', 'tx_id']);
        expect($rows)->toHaveCount(3)
            ->and($rows->pluck('person_id')->unique()->values()->all())->toHaveCount(1)
            ->and($rows[0]->status)->toBe('approved')
            ->and($rows[1]->kind)->toBe('selfcert')->and($rows[1]->status)->toBe('requested')->and($rows[1]->amount_cents)->toBe(800)
            ->and($rows[2]->status)->toBe('paid')->and($rows[2]->tx_id)->not->toBeNull();
    });
});
