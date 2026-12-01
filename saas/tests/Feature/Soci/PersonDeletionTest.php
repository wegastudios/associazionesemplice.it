<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Models\MedicalCertificate;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\CertificateService;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\Soci\Services\PersonDeletion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// «Elimina persona» = anonimizza (dal plugin, decisioni del 1/12/2026), dietro SAAS_PERSON_DELETE. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-10 10:00:00'));
    config(['saas.person_delete.enabled' => true]);
    $this->org = $this->createOrg('Polisportiva Delta');
    $this->user = $this->createUser('titolare-delta@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->user, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, fn (): Person => Person::create([
        'first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna.verdi@example.com', 'phone' => '333 1234567', 'card_number' => '7',
        'tax_code' => 'VRDGPP75B10F205B', 'birth_date' => '1975-02-10', 'birth_place' => 'Milano', 'address' => ['text' => 'Via Dante 3, Milano'],
        'iban' => 'IT60X0542811101000000123456', 'notes' => 'Allergica alle api', 'joined_on' => '2020-09-01',
    ]));
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

/**
 * I dettagli di una riga del registro, senza l'ora dell'azione che si aggiunge alle righe scritte in una transazione.
 *
 * @return array<string, mixed>|null
 */
function deletionAudit(string $action, string $subjectId): ?array
{
    $details = DB::table('audit.log')->where('action', $action)->where('subject_id', $subjectId)->value('details');
    if ($details === null) {
        return null;
    }
    $out = json_decode((string) $details, true);
    unset($out['action_at']);

    return $out;
}

/** Un file cifrato dell'associazione, come lo salvano certificati e rimborsi. */
function deletionStoredFile(string $orgId, string $name, string $content): array
{
    $file = UploadedFile::fake()->createWithContent($name, $content);
    $stored = app(EncryptedFiles::class)->store($orgId, (string) $file->getRealPath(), $name, 'application/pdf');

    return ['file_path' => $stored->path, 'file_mime' => $stored->mime, 'file_size' => $stored->size, 'file_sha256' => $stored->sha256];
}

it('rende anonima la scheda: dati personali, campi cifrati, tessera e matricola azzerati', function (): void {
    $message = $this->orgContext()->run($this->org->id, function (): string {
        Person::query()->findOrFail($this->anna->id)->forceFill(['matricola' => 4, 'privacy_consent_at' => now()])->save();

        return app(PersonDeletion::class)->delete($this->anna->id);
    });

    expect($message)->toBe(PersonDeletion::DELETED);
    $this->orgContext()->run($this->org->id, function (): void {
        $row = (array) DB::table('app.people')->where('id', $this->anna->id)->first();
        expect($row['first_name'])->toBe('Persona')
            ->and($row['last_name'])->toBe('anonimizzata #'.substr(str_replace('-', '', $this->anna->id), -8))
            ->and($row['anonymized_at'])->not->toBeNull()
            ->and($row['deleted_at'])->not->toBeNull()
            ->and(Person::query()->find($this->anna->id))->toBeNull();
        foreach (['email', 'card_number', 'matricola', 'user_id', 'left_reason', 'privacy_consent_at', 'tax_code_enc', 'tax_code_bidx', 'birth_date_enc', 'birth_place_enc', 'address_enc', 'phone_enc', 'iban_enc', 'notes_enc'] as $column) {
            expect($row[$column])->toBeNull($column);
        }
        expect(deletionAudit('person.deleted', $this->anna->id))->toBe(['type' => 'ordinary']);
    });
});

it('cancella tutori, accessi all\'area soci, certificati, giustificativi; rinomina fondi e voci dei pagamenti', function (): void {
    $orgId = $this->org->id;
    [$certPath, $refundPath, $minor] = $this->orgContext()->run($orgId, function () use ($orgId): array {
        $id = $this->anna->id;
        $minor = Person::create(['first_name' => 'Luca', 'last_name' => 'Verdi', 'birth_date' => now()->subYears(9)->toDateString()]);
        DB::table('app.guardians')->insert(['org_id' => $orgId, 'person_id' => $minor->id, 'guardian_person_id' => $id]);
        DB::table('app.member_login_tokens')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'kind' => 'staff', 'person_id' => $id, 'link_hash' => str_repeat('b', 64), 'expires_at' => now()->addDay()]);
        DB::table('app.member_sessions')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'token_hash' => str_repeat('a', 64), 'person_id' => $id, 'expires_at' => now()->addDay()]);
        DB::table('app.member_two_factor')->insert(['org_id' => $orgId, 'person_id' => $id, 'secret' => 'segreto-di-prova']);
        $cert = app(CertificateService::class)->add($id, ['kind' => 'agonistic', 'issued_on' => '2026-01-10', 'expires_on' => '2027-01-09', 'doctor' => 'Dr. Bianchi'],
            UploadedFile::fake()->createWithContent('certificato.pdf', '%PDF-1.4 certificato di Anna Verdi'));
        $refundFile = deletionStoredFile($orgId, 'scontrino.pdf', '%PDF-1.4 scontrino del treno');
        DB::table('app.volunteer_refunds')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'number' => 1, 'person_id' => $id, 'kind' => 'documented',
            'expense_date' => '2026-11-01', 'description' => 'Treno per la gara di Anna Verdi', 'amount_cents' => 1200] + $refundFile);
        DB::table('app.funds')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'name' => 'Rimborso Anna Verdi — Yoga', 'person_id' => $id]);
        DB::table('app.online_payments')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'person_id' => $id, 'provider' => 'stripe', 'status' => 'settled', 'amount_cents' => 3000,
            'items' => json_encode([['key' => 'q:'.$id.':2026', 'person_id' => $id, 'group' => 'Quota associativa', 'label' => 'Quota associativa 2026 · Anna Verdi', 'amount_cents' => 3000]])]);

        return [(string) $cert->file_path, $refundFile['file_path'], $minor];
    });
    expect(Storage::disk('org_files')->exists($certPath))->toBeTrue()->and(Storage::disk('org_files')->exists($refundPath))->toBeTrue();

    $message = $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($this->anna->id));

    expect($message)->toBe(PersonDeletion::DELETED.' Certificati medici cancellati.')
        ->and(Storage::disk('org_files')->exists($certPath))->toBeFalse()
        ->and(Storage::disk('org_files')->exists($refundPath))->toBeFalse();
    $this->orgContext()->run($orgId, function () use ($minor): void {
        $id = $this->anna->id;
        expect(DB::table('app.guardians')->where('person_id', $minor->id)->count())->toBe(0)
            ->and(DB::table('app.member_login_tokens')->where('person_id', $id)->count())->toBe(0)
            ->and(DB::table('app.member_sessions')->where('person_id', $id)->count())->toBe(0)
            ->and(DB::table('app.member_two_factor')->where('person_id', $id)->count())->toBe(0);

        $cert = (array) DB::table('app.medical_certs')->where('person_id', $id)->first();
        expect($cert['deleted_at'])->not->toBeNull()->and($cert['purge_reason'])->toBe('person_deleted');
        foreach (['kind_enc', 'doctor_enc', 'file_name_enc', 'file_path', 'file_sha256', 'issued_on', 'expires_on'] as $column) {
            expect($cert[$column])->toBeNull($column);
        }

        $refund = DB::table('app.volunteer_refunds')->where('person_id', $id)->first();
        expect($refund->description)->toBe('Dato cancellato')->and($refund->file_path)->toBeNull()->and((int) $refund->amount_cents)->toBe(1200)
            ->and(DB::table('app.funds')->where('person_id', $id)->value('name'))->toBe('Rimborso [anonimizzato] — Yoga');
        $items = json_decode((string) DB::table('app.online_payments')->where('person_id', $id)->value('items'), true);
        expect($items[0]['label'])->toBe('Quota associativa 2026 · Persona anonimizzata')->and($items[0]['amount_cents'])->toBe(3000);

        expect(deletionAudit('person.sensitive_purged', $id))->toBe(['certs' => 1, 'refunds' => 1]);
        // Nel registro delle azioni nessun nome, tipo o medico.
        $details = DB::table('audit.log')->pluck('details')->map(static fn ($d): string => (string) $d)->implode(' ');
        expect($details)->not->toContain('Verdi')->not->toContain('Anna')->not->toContain('Bianchi')->not->toContain('agonistic');
    });
});

it('si ferma con i blocchi del plugin: ospiti, accesso al gestionale, corso aperto, prenotazioni future e per altri', function (): void {
    $orgId = $this->org->id;
    $deletion = fn (): array => $this->orgContext()->run($orgId, fn (): array => app(PersonDeletion::class)->blockers(Person::query()->findOrFail($this->anna->id)));

    $guest = $this->orgContext()->run($orgId, fn (): Person => Person::create(['type' => 'guest', 'first_name' => 'Ospite', 'last_name' => 'Uno', 'host_person_id' => $this->anna->id]));
    expect($deletion())->toBe(['Il socio ha degli ospiti collegati: eliminali o spostali prima.'])
        ->and(fn () => $this->orgContext()->run($orgId, fn () => app(PersonDeletion::class)->delete($this->anna->id)))->toThrow(PeopleError::class, 'ospiti collegati');
    // L'ospite eliminato non blocca più: è anonimo e scollegato.
    $this->orgContext()->run($orgId, fn () => app(PersonDeletion::class)->delete($guest->id));
    expect($deletion())->toBe([]);

    $this->orgContext()->run($orgId, fn () => Person::query()->findOrFail($this->anna->id)->forceFill(['user_id' => (string) Str::uuid7()])->save());
    expect($deletion())->toBe(['È collegata a un accesso al gestionale: togli prima il collegamento.']);
    $this->orgContext()->run($orgId, fn () => Person::query()->findOrFail($this->anna->id)->forceFill(['user_id' => null])->save());

    [$course, $bruno] = $this->orgContext()->run($orgId, function () use ($orgId): array {
        $course = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1]]);
        app(ActivityService::class)->enroll($course->id, $this->anna->id, '2026-11');
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri']);
        $resource = (string) Str::uuid7();
        DB::table('app.resources')->insert(['org_id' => $orgId, 'id' => $resource, 'name' => 'Campo da tennis', 'typology' => 'daily']);
        DB::table('app.reservations')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'resource_id' => $resource, 'kind' => 'booking', 'person_id' => $this->anna->id,
            'starts_at' => '2026-11-20 00:00:00', 'ends_at' => '2026-11-21 00:00:00']);

        return [$course, $bruno];
    });
    expect($deletion())->toEqualCanonicalizing(['È iscritta a un corso: termina prima l\'iscrizione.', 'Ha prenotazioni future: annullale prima.']);

    $this->orgContext()->run($orgId, function () use ($orgId, $course, $bruno): void {
        app(ActivityService::class)->unenroll($course->id, $this->anna->id, '2026-11');
        DB::table('app.reservations')->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        $session = (string) Str::uuid7();
        DB::table('app.activity_sessions')->insert(['org_id' => $orgId, 'id' => $session, 'activity_id' => $course->id, 'session_date' => '2026-11-30']);
        DB::table('app.session_bookings')->insert(['org_id' => $orgId, 'id' => (string) Str::uuid7(), 'session_id' => $session, 'person_id' => $bruno->id, 'booked_by' => $this->anna->id]);
    });
    expect($deletion())->toBe(['Ha prenotato per altre persone a date future: annulla prima quelle prenotazioni.']);

    // Prenotazioni passate non bloccano.
    $this->travelTo(new DateTimeImmutable('2026-12-02 10:00:00'));
    expect($deletion())->toBe([]);
});

it('chiude gli importi a favore aperti dei corsi con la nota del plugin', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->sole()->id;
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3]]);
        app(MembershipService::class)->renewWithPayment($this->anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $this->anna->id, '2026-03');
        app(ActivityService::class)->collect($yoga->id, $this->anna->id, $cash, '2026-03-02', ['2026-03'], 9000);
        app(LessonExceptionService::class)->cancel($yoga->id, '2026-03-11', false, null, false, null);
        app(ActivityService::class)->unenroll($yoga->id, $this->anna->id, '2026-03');
        expect(app(LessonCreditService::class)->credits($yoga->id, $this->anna->id))->toHaveCount(1);
        $transactions = DB::table('app.transactions')->count();

        $message = app(PersonDeletion::class)->delete($this->anna->id);

        $credit = DB::table('app.lesson_credits')->where('person_id', $this->anna->id)->first();
        expect($credit->note)->toBe('dati della persona cancellati')->and($credit->closed_at)->not->toBeNull()->and((int) $credit->expired_cents)->toBe(1000)
            ->and(DB::table('app.transactions')->count())->toBe($transactions)
            // Quota e corso hanno la descrizione e la ricevuta: la descrizione resta, la nota lo dice.
            ->and($message)->toContain(' con ricevuta emessa ha')->toContain(' una descrizione che non si può più modificare: se contiene il nome della persona, resta.')
            ->not->toContain('riaprire');
    });
});

it('la rete di sicurezza notturna chiude anche gli importi a favore di chi era già eliminato', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->sole()->id;
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3]]);
        app(MembershipService::class)->renewWithPayment($this->anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $this->anna->id, '2026-03');
        app(ActivityService::class)->collect($yoga->id, $this->anna->id, $cash, '2026-03-02', ['2026-03'], 9000);
        app(LessonExceptionService::class)->cancel($yoga->id, '2026-03-11', false, null, false, null);
        app(ActivityService::class)->unenroll($yoga->id, $this->anna->id, '2026-03');
        // Eliminata senza passare dall'anonimizzazione (un errore, un'importazione): resta con i dati fino alla notte.
        Person::query()->findOrFail($this->anna->id)->delete();
        expect(DB::table('app.lesson_credits')->where('person_id', $this->anna->id)->value('closed_at'))->toBeNull();
    });

    $this->artisan('saas:people:purge')->assertSuccessful();

    $this->orgContext()->run($this->org->id, function (): void {
        $credit = DB::table('app.lesson_credits')->where('person_id', $this->anna->id)->first();
        expect($credit->note)->toBe('dati della persona cancellati')->and($credit->closed_at)->not->toBeNull()->and((int) $credit->expired_cents)->toBe(1000)
            ->and(DB::table('app.people')->where('id', $this->anna->id)->value('anonymized_at'))->not->toBeNull();
    });
});

it('chiude come rifiutate le richieste di iscrizione in attesa, sue e fatte da lei per altri; quelle decise restano', function (): void {
    $orgId = $this->org->id;
    [$mine, $forBruno, $approved, $other] = $this->orgContext()->run($orgId, function () use ($orgId): array {
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1]]);
        $pilates = app(ActivityService::class)->save(null, ['name' => 'Pilates', 'kind' => 'course', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [2]]);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri']);
        $carla = Person::create(['first_name' => 'Carla', 'last_name' => 'Gialli']);
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        DB::table('app.enrollment_requests')->insert([
            ['org_id' => $orgId, 'id' => $ids[0], 'activity_id' => $yoga->id, 'person_id' => $this->anna->id, 'booked_by' => null, 'status' => 'waiting', 'decided_at' => null],
            ['org_id' => $orgId, 'id' => $ids[1], 'activity_id' => $yoga->id, 'person_id' => $bruno->id, 'booked_by' => $this->anna->id, 'status' => 'waiting', 'decided_at' => null],
            ['org_id' => $orgId, 'id' => $ids[2], 'activity_id' => $pilates->id, 'person_id' => $this->anna->id, 'booked_by' => null, 'status' => 'approved', 'decided_at' => now()],
            ['org_id' => $orgId, 'id' => $ids[3], 'activity_id' => $yoga->id, 'person_id' => $carla->id, 'booked_by' => null, 'status' => 'waiting', 'decided_at' => null],
        ]);

        return $ids;
    });

    $this->orgContext()->run($orgId, fn () => app(PersonDeletion::class)->delete($this->anna->id));

    $this->orgContext()->run($orgId, function () use ($mine, $forBruno, $approved, $other): void {
        $status = static fn (string $id): mixed => DB::table('app.enrollment_requests')->where('id', $id)->value('status');
        expect($status($mine))->toBe('rejected')->and($status($forBruno))->toBe('rejected')
            ->and($status($approved))->toBe('approved')->and($status($other))->toBe('waiting')
            ->and(DB::table('app.enrollment_requests')->where('id', $mine)->value('decided_at'))->not->toBeNull()
            ->and(deletionAudit('person.course_links_closed', $this->anna->id))->toEqual(['requests' => 2, 'payer' => 0]);
    });
});

it('toglie il «pagato da» dei corsi: i mesi li paga di nuovo la persona iscritta', function (): void {
    $orgId = $this->org->id;
    [$bruno, $yoga] = $this->orgContext()->run($orgId, function (): array {
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1]]);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri']);
        app(ActivityService::class)->enroll($yoga->id, $bruno->id, '2026-11');
        DB::table('app.enrollments')->where('activity_id', $yoga->id)->where('person_id', $bruno->id)->update(['paid_by' => $this->anna->id, 'paid_by_until' => '2026-11']);

        return [$bruno, $yoga];
    });

    $this->orgContext()->run($orgId, fn () => app(PersonDeletion::class)->delete($this->anna->id));

    $this->orgContext()->run($orgId, function () use ($bruno, $yoga): void {
        $row = DB::table('app.enrollments')->where('activity_id', $yoga->id)->where('person_id', $bruno->id)->first();
        expect($row->paid_by)->toBeNull()->and($row->paid_by_until)->toBeNull()
            ->and(deletionAudit('person.course_links_closed', $this->anna->id))->toEqual(['requests' => 0, 'payer' => 1]);
    });
});

it('avvisa che il libro soci degli anni chiusi resta', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-15 10:00:00'));
    $message = $this->orgContext()->run($this->org->id, function (): string {
        app(MembershipService::class)->renewWithPayment($this->anna->id, Account::query()->sole()->id, 2500);
        $years = app(FiscalYearService::class);
        $years->close($years->yearFor(now()->format('Y-m-d')));

        return app(PersonDeletion::class)->delete($this->anna->id);
    });

    expect($message)->toContain('restano nei libri degli anni fiscali già chiusi (1 libro), perché la legge chiede di conservarli');
});

it('scrive fund.created nel registro senza il nome del fondo', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $id = app(FundService::class)->create('Rimborso Anna Verdi — Yoga', null, $this->anna->id, 500, null);
        expect(deletionAudit('fund.created', $id))->toBe(['cents' => 500]);
    });
});

it('dal gestionale: pulsante, conferma, messaggio e scheda che non si apre più; i blocchi tornano come errore', function (): void {
    $id = $this->anna->id;
    $this->actingAs($this->user)->get("/gestionale/soci/{$id}")->assertInertia(fn (Assert $page) => $page->where('canDelete', true));

    $guest = $this->orgContext()->run($this->org->id, fn (): Person => Person::create(['type' => 'guest', 'first_name' => 'Ospite', 'last_name' => 'Due', 'host_person_id' => $id]));
    $this->post("/gestionale/soci/{$id}/elimina")->assertSessionHasErrors(['ledger' => 'Il socio ha degli ospiti collegati: eliminali o spostali prima.']);

    $this->post("/gestionale/soci/{$guest->id}/elimina")->assertRedirect('/gestionale/soci');
    $this->post("/gestionale/soci/{$id}/elimina")->assertRedirect('/gestionale/soci')->assertSessionHas('status', PersonDeletion::DELETED);
    $this->get("/gestionale/soci/{$id}")->assertNotFound();
    $this->post("/gestionale/soci/{$id}/elimina")->assertSessionHasErrors(['ledger' => 'Persona non trovata.']);
});

it('il commercialista non elimina', function (): void {
    $accountant = $this->createUser('commercialista-delta@example.com', twoFactor: true);
    $this->addOperator($this->org, $accountant, OrgRole::Accountant);

    $this->actingAs($accountant)->post("/gestionale/soci/{$this->anna->id}/elimina")->assertForbidden();
    $this->get("/gestionale/soci/{$this->anna->id}")->assertInertia(fn (Assert $page) => $page->where('canDelete', false));
});

it('con l\'interruttore spento non c\'è il pulsante e la rotta non esiste', function (): void {
    config(['saas.person_delete.enabled' => false]);

    $this->actingAs($this->user)->get("/gestionale/soci/{$this->anna->id}")->assertInertia(fn (Assert $page) => $page->where('canDelete', false)->where('settings.keep_months', null));
    $this->post("/gestionale/soci/{$this->anna->id}/elimina")->assertNotFound();
    $this->orgContext()->run($this->org->id, fn () => expect(Person::query()->find($this->anna->id))->not->toBeNull());
});

it('di notte anonimizza le persone eliminate rimaste con i dati, solo con l\'interruttore acceso', function (): void {
    $this->orgContext()->run($this->org->id, fn () => Person::query()->findOrFail($this->anna->id)->delete());

    config(['saas.person_delete.enabled' => false]);
    $this->artisan('saas:people:purge')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.people')->where('id', $this->anna->id)->value('anonymized_at'))->toBeNull());

    config(['saas.person_delete.enabled' => true]);
    $this->artisan('saas:people:purge')->assertSuccessful();
    $this->orgContext()->run($this->org->id, function (): void {
        $row = DB::table('app.people')->where('id', $this->anna->id)->first();
        expect($row->anonymized_at)->not->toBeNull()->and($row->first_name)->toBe('Persona')->and($row->email)->toBeNull()->and($row->tax_code_enc)->toBeNull()
            ->and(DB::table('audit.log')->where('action', 'person.anonymized')->where('subject_id', $this->anna->id)->exists())->toBeTrue();
    });
});

it('il certificato tolto a mano diventa una traccia vuota, con il motivo', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cert = app(CertificateService::class)->add($this->anna->id, ['kind' => 'non_agonistic', 'issued_on' => '2026-01-10', 'expires_on' => '2027-01-09', 'doctor' => 'Dr. Rossi'],
            UploadedFile::fake()->createWithContent('cert.pdf', '%PDF-1.4 certificato'));
        app(CertificateService::class)->delete($cert->id);

        $row = (array) DB::table('app.medical_certs')->where('id', $cert->id)->first();
        expect($row['purge_reason'])->toBe('manual')->and($row['kind_enc'])->toBeNull()->and($row['doctor_enc'])->toBeNull()
            ->and($row['issued_on'])->toBeNull()->and($row['expires_on'])->toBeNull()
            ->and(MedicalCertificate::query()->find($cert->id))->toBeNull()
            ->and(deletionAudit('medical.purged', $cert->id))->toBe(['reason' => 'manual']);
    });
});
