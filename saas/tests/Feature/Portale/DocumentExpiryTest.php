<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Retention\LedgerAttachmentsRetention;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\RetainedDocument;
use App\Modules\Portale\Entitlements\DocumentExpiry;
use App\Modules\Portale\Entitlements\EntitlementReader;
use App\Modules\Portale\Notifications\DocumentExpiryNotice;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * Documenti a fine conservazione (decisioni del titolare del 9/12/2026): regole delle scadenze, prova a vuoto che non
 * scrive, avvisi a lotti (mai una cancellazione senza avviso di almeno 7 giorni prima), Archivio documenti che tiene
 * tutto 10 anni, e gli allegati della prima nota che perdono il file ma tengono la riga. Dati inventati.
 */

final class FakeRetainedDocs implements DocumentRetention
{
    /** @var list<RetainedDocument> */
    public static array $docs = [];

    /** @var list<string> */
    public static array $forgotten = [];

    public function label(): string
    {
        return 'documenti di prova';
    }

    public function documents(): iterable
    {
        return self::$docs;
    }

    public function forget(array $ids): int
    {
        self::$forgotten = [...self::$forgotten, ...$ids];
        self::$docs = array_values(array_filter(self::$docs, static fn (RetainedDocument $d): bool => ! in_array($d->id, $ids, true)));

        return count($ids);
    }
}

/** @param  array<string, array<string, mixed>>  $packages */
function docExpiryRights(string $orgId, array $packages): void
{
    $claims = ['sub' => $orgId, 'ref' => 'sub_prova', 'rev' => 1, 'status' => 'active', 'until' => '2099-12-31', 'trial_ends' => null,
        'members' => 10, 'operators' => 3, 'storage_gb' => 1, 'partner' => null, 'packages' => (object) $packages];
    DB::table('core.org_entitlements')->upsert([['org_id' => $orgId, 'rev' => 1, 'status' => 'active', 'until' => '2099-12-31',
        'claims' => json_encode($claims, JSON_THROW_ON_ERROR), 'token' => 'prova', 'received_at' => now()]],
        ['org_id'], ['rev', 'status', 'until', 'claims', 'token', 'received_at']);
    app(EntitlementReader::class)->forget($orgId);
    app()->forgetScopedInstances();
}

/** Un documento di un anno senza anno fiscale nel gestionale (il 2001): scade 12 mesi dopo il caricamento. */
function oldDoc(string $id, CarbonImmutable $storedAt): RetainedDocument
{
    return new RetainedDocument($id, CarbonImmutable::parse('2001-05-10'), $storedAt, 1048576);
}

beforeEach(function (): void {
    Notification::fake();
    FakeRetainedDocs::$docs = [];
    FakeRetainedDocs::$forgotten = [];
    app()->tag([FakeRetainedDocs::class], DocumentRetention::TAG);
    $this->org = $this->createOrg('Circolo Velico Lario');
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    docExpiryRights($this->org->id, []);
});

it('calcola le scadenze con le regole del 9/12: chiusura, chiusura in ritardo, anno mai chiuso, Archivio, senza anni', function (): void {
    $d = static fn (string $s): CarbonImmutable => CarbonImmutable::parse($s);
    $closed = [['starts' => $d('2025-01-01'), 'ends' => $d('2025-12-31'), 'closed' => $d('2026-01-15')]];
    $late = [['starts' => $d('2025-01-01'), 'ends' => $d('2025-12-31'), 'closed' => $d('2026-03-20')]];
    $open = [['starts' => $d('2025-01-01'), 'ends' => $d('2025-12-31'), 'closed' => null]];
    $doc = static fn (string $date): RetainedDocument => new RetainedDocument('x', $d($date), $d($date), 1);
    $at = static fn (array $r): string => $r[0]->toDateString().($r[1] ? ' mai chiuso' : '');

    expect($at(DocumentExpiry::expiry($doc('2025-12-30'), $closed, false, false)))->toBe('2027-01-15')
        ->and($at(DocumentExpiry::expiry($doc('2025-01-01'), $closed, false, false)))->toBe('2027-01-15')
        ->and($at(DocumentExpiry::expiry($doc('2025-06-10'), $late, false, false)))->toBe('2027-03-20')
        ->and($at(DocumentExpiry::expiry($doc('2025-06-10'), $open, false, false)))->toBe('2027-12-31 mai chiuso')
        ->and($at(DocumentExpiry::expiry($doc('2025-06-10'), $closed, true, false)))->toBe('2035-12-31')
        ->and($at(DocumentExpiry::expiry($doc('2025-06-10'), [], false, false)))->toBe('2026-06-10')
        // Archivio disdetto: l'anno chiuso conta dalla chiusura; l'anno aperto 12 mesi dal caricamento.
        ->and($at(DocumentExpiry::expiry($doc('2025-06-10'), $closed, false, true)))->toBe('2027-01-15')
        ->and($at(DocumentExpiry::expiry($doc('2025-06-10'), $open, false, true)))->toBe('2026-06-10');
});

it('a interruttore spento non fa niente; la prova a vuoto conta e non scrive né avvisa', function (): void {
    config(['saas.addons.purge_enabled' => false]);
    $today = CarbonImmutable::today();
    FakeRetainedDocs::$docs = [oldDoc('a', $today->subDays(400)), oldDoc('b', $today->subDays(330)), oldDoc('c', $today->subDays(10))];

    expect(app(DocumentExpiry::class)->run($today)['orgs'])->toBe(0);
    $r = app(DocumentExpiry::class)->run($today, dryRun: true);

    expect($r['orgs'])->toBe(1)->and($r['documents'])->toBe(3)->and($r['expired'])->toBe(1)->and($r['soon'])->toBe(1)
        ->and($r['notified'] + $r['purged'])->toBe(0)
        ->and($r['lines'][0])->toContain("ENTE {$this->org->id}: documenti 3; già scaduti 1")
        ->and(DB::table('core.document_expiry')->exists())->toBeFalse()
        ->and(FakeRetainedDocs::$forgotten)->toBe([]);
    Notification::assertNothingSent();

    Artisan::call('saas:documents:expire', ['--dry-run' => true]);
    expect(Artisan::output())->toContain('RIEPILOGO (prova a vuoto): enti 1; file 3; già scaduti 1; in scadenza entro 60 giorni 1');
});

it('avvisa per lotti e cancella mai prima di 7 giorni dal primo avviso, solo i file del lotto', function (): void {
    config(['saas.addons.purge_enabled' => true]);
    $t = CarbonImmutable::today();
    // «a» è scaduto da 35 giorni, «b» scade tra 25.
    FakeRetainedDocs::$docs = [oldDoc('a', $t->subDays(400)), oldDoc('b', $t->addDays(25)->subMonthsNoOverflow(12))];
    $expiry = app(DocumentExpiry::class);

    expect($expiry->run($t)['notified'])->toBe(1)
        ->and(DB::table('core.document_expiry')->where('org_id', $this->org->id)->value('purge_on'))->toBe($t->addDays(7)->toDateString())
        ->and($expiry->run($t->addDays(3))['notified'] + $expiry->run($t->addDays(3))['purged'])->toBe(0);

    expect($expiry->run($t->addDays(7))['purged'])->toBe(1)->and(FakeRetainedDocs::$forgotten)->toBe(['a']);

    // Lotto nuovo per «b»: primo avviso a 17 giorni (vale anche quello dei 30), poi quello dei 7, poi la cancellazione.
    expect($expiry->run($t->addDays(8))['notified'])->toBe(1)
        ->and($expiry->run($t->addDays(10))['notified'])->toBe(0)
        ->and($expiry->run($t->addDays(18))['notified'])->toBe(1)
        ->and($expiry->run($t->addDays(25))['purged'])->toBe(1)
        ->and(FakeRetainedDocs::$forgotten)->toBe(['a', 'b'])
        ->and($expiry->run($t->addDays(26))['notified'] + $expiry->run($t->addDays(26))['purged'])->toBe(0);
    Notification::assertSentOnDemandTimes(DocumentExpiryNotice::class, 3);
});

it('a servizio finito non cancella nessun file; alla riattivazione gli avvisi ripartono da capo', function (): void {
    config(['saas.addons.purge_enabled' => true]);
    $t = CarbonImmutable::today();
    FakeRetainedDocs::$docs = [oldDoc('a', $t->subDays(400))];
    $expiry = app(DocumentExpiry::class);
    $state = fn (): mixed => DB::table('core.document_expiry')->where('org_id', $this->org->id)->value('purge_on');
    expect($expiry->run($t)['notified'])->toBe(1)->and($state())->toBe($t->addDays(7)->toDateString());

    // Sospesa prima del giorno della cancellazione: il file resta per tutti i 12 mesi e il lotto avvisato si azzera.
    DB::table('core.orgs')->where('id', $this->org->id)->update(['status' => 'suspended']);
    foreach ([7, 100, 360] as $days) {
        $r = $expiry->run($t->addDays($days));
        expect($r['purged'] + $r['notified'] + $r['orgs'])->toBe(0);
    }
    expect($state())->toBeNull()->and(FakeRetainedDocs::$forgotten)->toBe([]);

    // Riattivata: prima un avviso nuovo, poi almeno 7 giorni per scaricare.
    DB::table('core.orgs')->where('id', $this->org->id)->update(['status' => 'active']);
    expect($expiry->run($t->addDays(361)))->toMatchArray(['notified' => 1, 'purged' => 0])
        ->and($state())->toBe($t->addDays(368)->toDateString())->and(FakeRetainedDocs::$forgotten)->toBe([]);

    // Abbonamento già scaduto ma non ancora segnato come sospeso: vale lo stesso.
    DB::table('core.org_entitlements')->where('org_id', $this->org->id)->update(['until' => $t->addDays(367)->toDateString()]);
    expect($expiry->run($t->addDays(368))['purged'])->toBe(0)->and(FakeRetainedDocs::$forgotten)->toBe([]);
});

it('con l\'Archivio documenti, anche con il vecchio codice dell\'Archivio delle fatture, non scade niente prima dei 10 anni', function (): void {
    config(['saas.addons.purge_enabled' => true]);
    $t = CarbonImmutable::today();
    FakeRetainedDocs::$docs = [oldDoc('a', $t->subYears(3))];

    foreach (['documents_archive', 'einvoice_archive'] as $code) {
        docExpiryRights($this->org->id, [$code => []]);
        expect(app(DocumentExpiry::class)->run($t)['notified'])->toBe(0);
    }
    expect(DB::table('core.document_expiry')->where('org_id', $this->org->id)->value('archive_seen_on'))->toBe($t->toDateString());

    // Disdetto e finito il periodo pagato (il pacchetto non c'è più): la prova a vuoto lo dice e il file scade.
    docExpiryRights($this->org->id, []);
    $r = app(DocumentExpiry::class)->run($t, dryRun: true);
    expect($r['expired'])->toBe(1)->and($r['lines'][0])->toContain('Archivio disdetto');
    Notification::assertNothingSent();
});

it('non tocca le associazioni senza abbonamento dal portale', function (): void {
    config(['saas.addons.purge_enabled' => true]);
    // Una seconda associazione creata a mano, senza abbonamento: si conta solo la prima.
    $this->createOrg('Pro loco senza abbonamento');
    $r = app(DocumentExpiry::class)->run(dryRun: true);

    expect($r['orgs'])->toBe(1)->and($r['lines'])->toHaveCount(1)->and($r['lines'][0])->toContain($this->org->id);
});

it('l\'avviso dice quanti file, quando, dove scaricarli e di chiudere l\'anno', function (): void {
    $mail = (new DocumentExpiryNotice('Anna', 'Polisportiva Alfa', 12, '15/01/2027', true))->toMail(new stdClass);
    $text = implode("\n", $mail->introLines);

    expect($mail->subject)->toBe('Associazione Semplice · 12 file dei documenti si cancellano il 15/01/2027')
        ->and($text)->toContain('Si cancellano solo i file')
        ->and($text)->toContain('Gestionale → Esportazione completa')
        ->and($text)->toContain('a carico dell\'associazione')
        ->and($text)->toContain('non hai ancora chiuso')
        ->and($text)->toContain('fino a 10 anni')
        ->and($text)->not->toContain('a norma');
});

it('gli allegati della prima nota perdono il file e tengono la riga, anche nell\'anno chiuso', function (): void {
    config(['saas.ledger_attachments.enabled' => true]);
    [$id, $path] = $this->orgContext()->run($this->org->id, function (): array {
        $ledger = app(Ledger::class);
        $tx = $ledger->recordExpense(new Expense(now()->toDateString(), Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), 4250, null, 'Corde e moschettoni'));
        app(TransactionAttachments::class)->add($tx, [UploadedFile::fake()->createWithContent('scontrino.pdf', '%PDF-1.4 scontrino')]);
        app(FiscalYearService::class)->close((int) DB::table('app.transactions')->where('id', $tx)->value('fiscal_year'));
        $row = DB::table('app.transaction_attachments')->first(['id', 'file_path']);

        return [(string) $row?->id, (string) $row?->file_path];
    });
    expect(Storage::disk('org_files')->exists($path))->toBeTrue();

    $this->orgContext()->run($this->org->id, function () use ($id, $path): void {
        $source = app(LedgerAttachmentsRetention::class);
        expect(iterator_to_array($source->documents(), false))->toHaveCount(1)
            ->and($source->forget([$id]))->toBe(1)
            ->and(iterator_to_array($source->documents(), false))->toBe([]);
        $row = DB::table('app.transaction_attachments')->where('id', $id)->first(['file_path', 'removed_at', 'removed_by', 'expired_at']);
        expect($row?->file_path)->toBeNull()->and($row?->removed_at)->not->toBeNull()->and($row?->removed_by)->toBeNull()->and($row?->expired_at)->not->toBeNull()
            ->and(Storage::disk('org_files')->exists($path))->toBeFalse()
            ->and(DB::table('audit.log')->where('action', 'ledger.attachments_expired')->exists())->toBeTrue();
    });
    Storage::disk('org_files')->deleteDirectory('/');
});

it('con l\'Archivio disdetto ma ancora pagato avvisa prima della fine del periodo, non dopo', function (): void {
    $doc = oldDoc('d1', CarbonImmutable::parse('2026-01-10'));
    $years = [];
    // Si rinnova: 10 anni. Disdetto con fine il 31/3/2027: il giorno dopo, perché il caricamento + 12 mesi è già passato.
    expect(DocumentExpiry::expiry($doc, $years, true, false)[0]->toDateString())->toBe('2036-01-10')
        ->and(DocumentExpiry::expiry($doc, $years, true, false, CarbonImmutable::parse('2027-03-31'))[0]->toDateString())->toBe('2027-04-01')
        // Fine dell'Archivio prima dei 12 mesi dal caricamento: vale la regola della disdetta.
        ->and(DocumentExpiry::expiry($doc, $years, true, false, CarbonImmutable::parse('2026-06-30'))[0]->toDateString())->toBe('2027-01-10');
});

it('legge la fine dell\'Archivio dai diritti: solo le righe v3 tolte; il rinnovo, la disdetta del servizio e il ritardo non danno una fine', function (): void {
    $engine = app(DocumentExpiry::class);
    $put = function (array $claims): void {
        DB::table('core.org_entitlements')->where('org_id', $this->org->id)->update(['claims' => json_encode($claims, JSON_THROW_ON_ERROR)]);
    };
    $line = fn (string $code, ?string $retired): array => ['id' => 'l'.$code, 'kind' => 'addon', 'code' => $code, 'version' => 1, 'qty' => 1, 'period' => 'year',
        'net_cents' => null, 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'retired_on' => $retired, 'for' => null];

    $put(['status' => 'active', 'until' => '2027-01-01']);
    expect($engine->archiveEnds($this->org->id))->toBeNull();
    $put(['status' => 'cancelled', 'until' => '2027-02-15']);
    expect($engine->archiveEnds($this->org->id))->toBeNull();
    $put(['status' => 'past_due', 'until' => '2027-02-15']);
    expect($engine->archiveEnds($this->org->id))->toBeNull();
    $put(['status' => 'active', 'until' => '2027-12-31', 'subscription' => ['v' => 3, 'lines' => [$line('documents_archive', null)]]]);
    expect($engine->archiveEnds($this->org->id))->toBeNull();
    $put(['status' => 'active', 'until' => '2027-12-31', 'subscription' => ['v' => 3, 'lines' => [$line('documents_archive', '2027-03-31'), $line('einvoice_archive', '2027-02-28')]]]);
    expect($engine->archiveEnds($this->org->id)?->toDateString())->toBe('2027-03-31');
    $put(['status' => 'cancelled', 'until' => '2027-01-31', 'subscription' => ['v' => 3, 'lines' => [$line('documents_archive', '2027-03-31')]]]);
    expect($engine->archiveEnds($this->org->id)?->toDateString())->toBe('2027-03-31');
});
