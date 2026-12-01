<?php

declare(strict_types=1);

use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Contabilita\Contracts\AttachmentsAdded;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Rules\AttachmentRules;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Allegati dei movimenti di prima nota (passo E9a): tipi, dimensioni, doppioni, spazio, registro, «Togli», interruttore,
// copia di sicurezza. Dati inventati.

beforeEach(function (): void {
    config(['saas.ledger_attachments.enabled' => true]);
    $this->org = $this->createOrg('Circolo Velico Lario');
    $this->owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

/** Una spesa inventata in prima nota: l'id del movimento. */
function attachExpense(string $description = 'Corde e moschettoni'): string
{
    $ledger = app(Ledger::class);

    return $ledger->recordExpense(new Expense(now()->toDateString(), Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), 4250, null, $description));
}

function attachPdf(string $name = 'scontrino.pdf', string $content = '%PDF-1.4 scontrino del negozio di nautica'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

it('regole pure: messaggi del plugin per file vuoti, troppo grandi o non ammessi', function (): void {
    expect(AttachmentRules::check('scontrino.pdf', 0, 'application/pdf'))->toBe('Il file «scontrino.pdf» è vuoto.')
        ->and(AttachmentRules::check('scontrino.pdf', AttachmentRules::MAX_BYTES + 1, 'application/pdf'))->toBe('Il file «scontrino.pdf» supera i 10 MB.')
        ->and(AttachmentRules::check('nota.txt', 10, 'text/plain'))->toBe('Il file «nota.txt» non è ammesso: si accettano PDF e foto (JPG, PNG, WebP, HEIC).')
        ->and(AttachmentRules::check('foto.png', 10, 'application/pdf'))->toContain('non è ammesso')
        ->and(AttachmentRules::check('foto.JPG', 10, 'image/jpeg'))->toBeNull()
        ->and(AttachmentRules::displayName('C:\\cartella\\fattura<1>.pdf'))->toBe('fattura1.pdf')
        ->and(AttachmentRules::displayName(''))->toBe('documento')
        ->and(AttachmentRules::formatSize(2048))->toBe('2 KB')
        ->and(AttachmentRules::formatSize(1572864))->toBe('1,5 MB');
});

it('allega più file cifrati a una spesa, uno per volta o insieme, e lancia AttachmentsAdded', function (): void {
    Event::fake([AttachmentsAdded::class]);
    $this->orgContext()->run($this->org->id, function (): void {
        $tx = attachExpense();
        $s = app(TransactionAttachments::class);
        expect($s->add($tx, [attachPdf(), UploadedFile::fake()->createWithContent('foto.jpg', "\xFF\xD8\xFF foto dello scontrino")]))->toBe(2);

        $pdf = DB::table('app.transaction_attachments')->where('transaction_id', $tx)->where('file_sha256', hash('sha256', '%PDF-1.4 scontrino del negozio di nautica'))->first();
        expect(DB::table('app.transaction_attachments')->where('transaction_id', $tx)->count())->toBe(2)
            ->and($pdf?->file_mime)->toBe('application/pdf')
            ->and(Storage::disk('org_files')->get((string) $pdf?->file_path))->not->toContain('nautica')
            ->and($s->forTransactions([$tx])[$tx])->toHaveCount(2)
            ->and(array_column($s->forTransactions([$tx])[$tx], 'name'))->toContain('scontrino.pdf', 'foto.jpg')
            ->and(DB::table('audit.log')->where('action', 'ledger.attachment_added')->count())->toBe(2);
    });
    Event::assertDispatched(AttachmentsAdded::class, fn (AttachmentsAdded $e): bool => count($e->attachmentIds) === 2);
});

it('rifiuta file vuoti, troppo grandi, di tipo non ammesso, doppioni e oltre i 10 per movimento, con i testi del plugin', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $tx = attachExpense();
        $s = app(TransactionAttachments::class);
        expect(fn () => $s->add($tx, [UploadedFile::fake()->createWithContent('vuoto.pdf', '')]))->toThrow(LedgerError::class, 'Il file «vuoto.pdf» è vuoto.')
            ->and(fn () => $s->add($tx, [UploadedFile::fake()->create('enorme.pdf', 11 * 1024, 'application/pdf')]))->toThrow(LedgerError::class, 'Il file «enorme.pdf» supera i 10 MB.')
            ->and(fn () => $s->add($tx, [UploadedFile::fake()->createWithContent('virus.exe', "MZ\x90\x00")]))->toThrow(LedgerError::class, 'Il file «virus.exe» non è ammesso: si accettano PDF e foto (JPG, PNG, WebP, HEIC).')
            ->and(fn () => $s->add($tx, [attachPdf('a.pdf'), attachPdf('b.pdf')]))->toThrow(LedgerError::class, 'Il file «b.pdf» è già allegato.')
            ->and(fn () => $s->add($tx, []))->toThrow(LedgerError::class, 'Scegli almeno un file da allegare.');
        // Un file rifiutato nel gruppo: non si salva nessuno degli altri.
        expect(DB::table('app.transaction_attachments')->count())->toBe(0);

        $s->add($tx, [attachPdf()]);
        expect(fn () => $s->add($tx, [attachPdf('copia.pdf')]))->toThrow(LedgerError::class, 'Il file «copia.pdf» è già allegato.');
        $s->add($tx, array_map(static fn (int $i): UploadedFile => attachPdf("f{$i}.pdf", "%PDF-1.4 numero {$i}"), range(1, 9)));
        expect(fn () => $s->add($tx, [attachPdf('undici.pdf', '%PDF-1.4 undici')]))->toThrow(LedgerError::class, 'Al massimo 10 allegati per movimento.')
            ->and(DB::table('app.transaction_attachments')->count())->toBe(10);
    });
});

it('a spazio del piano esaurito non salva nulla', function (): void {
    app()->instance(StorageQuota::class, new class implements StorageQuota
    {
        public function assertRoom(string $orgId, int $incomingBytes): void
        {
            throw new StorageFull('Lo spazio del piano è esaurito.');
        }
    });
    $this->orgContext()->run($this->org->id, function (): void {
        $tx = attachExpense();
        expect(fn () => app(TransactionAttachments::class)->add($tx, [attachPdf()]))->toThrow(LedgerError::class, 'Lo spazio del piano è esaurito: gli allegati non sono stati salvati.')
            ->and(DB::table('app.transaction_attachments')->count())->toBe(0);
    });
});

it('non allega a un movimento annullato né in un anno fiscale chiuso, dove non si toglie nemmeno', function (): void {
    $year = (int) now()->format('Y');
    $this->orgContext()->run($this->org->id, function () use ($year): void {
        $s = app(TransactionAttachments::class);
        $voided = attachExpense('Spesa sbagliata');
        app(Ledger::class)->void($voided, 'Registrata due volte');
        expect(fn () => $s->add($voided, [attachPdf()]))->toThrow(LedgerError::class, 'Movimento non trovato o annullato.');

        $tx = attachExpense();
        $s->add($tx, [attachPdf()]);
        $id = (string) DB::table('app.transaction_attachments')->value('id');
        app(FiscalYearService::class)->close($year);
        expect(fn () => $s->add($tx, [attachPdf('altro.pdf', '%PDF-1.4 altro')]))->toThrow(LedgerError::class, "L'anno fiscale {$year} è chiuso: per modificarlo va riaperto.")
            ->and(fn () => $s->remove($id))->toThrow(LedgerError::class, "L'anno fiscale {$year} è chiuso: per modificarlo va riaperto.");
    });
});

it('ogni apertura va nel registro; «Togli» cancella il file e lascia la riga', function (): void {
    $accountant = $this->createUser('commercialista@example.com', twoFactor: true);
    $this->addOperator($this->org, $accountant, OrgRole::Accountant);
    [$tx, $id, $path] = $this->orgContext()->run($this->org->id, function (): array {
        $tx = attachExpense();
        app(TransactionAttachments::class)->add($tx, [attachPdf()]);
        $row = DB::table('app.transaction_attachments')->first();

        return [$tx, (string) $row?->id, (string) $row?->file_path];
    });

    // Il commercialista vede e apre, ma non aggiunge né toglie.
    $content = $this->actingAs($accountant)->get("/gestionale/prima-nota/allegati/{$id}")->assertOk()->streamedContent();
    expect($content)->toBe('%PDF-1.4 scontrino del negozio di nautica');
    $this->post("/gestionale/prima-nota/{$tx}/allegati", ['files' => [attachPdf('altro.pdf', '%PDF-1.4 altro')]])->assertForbidden();
    $this->post("/gestionale/prima-nota/allegati/{$id}/togli")->assertForbidden();
    expect($this->orgContext()->run($this->org->id, fn (): int => DB::table('audit.log')->where('action', 'ledger.attachment_read')->count()))->toBe(1);

    $this->actingAs($this->owner)->get('/gestionale/prima-nota')->assertInertia(fn (Assert $page) => $page->component('Contabilita/PrimaNota')
        ->where('attachmentsOn', true)->has('rows.0.attachments', 1)->where('rows.0.attachments.0.name', 'scontrino.pdf'));
    $this->from('/gestionale/prima-nota')->post("/gestionale/prima-nota/allegati/{$id}/togli")
        ->assertRedirect('/gestionale/prima-nota')->assertSessionHas('status', 'Allegato tolto dall\'elenco (resta nel registro delle azioni).');

    $this->orgContext()->run($this->org->id, function () use ($id, $path): void {
        $row = DB::table('app.transaction_attachments')->where('id', $id)->first();
        expect($row?->removed_at)->not->toBeNull()->and($row?->removed_by)->toBe($this->owner->id)->and($row?->file_path)->toBeNull()
            ->and($row?->file_sha256)->toBe(hash('sha256', '%PDF-1.4 scontrino del negozio di nautica'))
            ->and(Storage::disk('org_files')->exists($path))->toBeFalse()
            ->and(DB::table('audit.log')->where('action', 'ledger.attachment_removed')->count())->toBe(1);
    });
    $this->get("/gestionale/prima-nota/allegati/{$id}")->assertNotFound();
    $this->post("/gestionale/prima-nota/allegati/{$id}/togli")->assertSessionHasErrors(['ledger' => 'Allegato non trovato.']);
});

it('la nuova spesa registra anche i suoi allegati, tutto o niente', function (): void {
    Event::fake([AttachmentsAdded::class]);
    [$cash, $cost] = $this->orgContext()->run($this->org->id, fn (): array => [Account::query()->sole()->id, (string) app(Ledger::class)->categoryFor(CategoryKind::GeneralCost)]);
    $expense = ['date' => now()->toDateString(), 'account_id' => $cash, 'category_id' => $cost, 'amount' => '18,40', 'description' => 'Cancelleria'];

    $this->actingAs($this->owner)->post('/gestionale/prima-nota/spese', $expense + ['files' => [attachPdf('nota.txt', 'testo')]])
        ->assertSessionHasErrors(['ledger' => 'Il file «nota.txt» non è ammesso: si accettano PDF e foto (JPG, PNG, WebP, HEIC).']);
    expect($this->orgContext()->run($this->org->id, fn (): int => DB::table('app.transactions')->count()))->toBe(0);

    $this->post('/gestionale/prima-nota/spese', $expense + ['files' => [attachPdf(), attachPdf('fattura.pdf', '%PDF-1.4 fattura')]])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Spesa registrata con 2 allegati.');
    $this->orgContext()->run($this->org->id, function (): void {
        $tx = (string) DB::table('app.transactions')->value('id');
        expect(DB::table('app.transaction_attachments')->where('transaction_id', $tx)->count())->toBe(2);
    });
    Event::assertDispatchedTimes(AttachmentsAdded::class, 1);
});

it('con l\'interruttore spento niente pagine né rotte; i file restano', function (): void {
    [$tx, $id] = $this->orgContext()->run($this->org->id, function (): array {
        $tx = attachExpense();
        app(TransactionAttachments::class)->add($tx, [attachPdf()]);

        return [$tx, (string) DB::table('app.transaction_attachments')->value('id')];
    });
    config(['saas.ledger_attachments.enabled' => false]);

    $this->actingAs($this->owner)->get("/gestionale/prima-nota/allegati/{$id}")->assertNotFound();
    $this->post("/gestionale/prima-nota/{$tx}/allegati", ['files' => [attachPdf('altro.pdf', '%PDF-1.4 altro')]])->assertNotFound();
    $this->post("/gestionale/prima-nota/allegati/{$id}/togli")->assertNotFound();
    $this->get('/gestionale/prima-nota')->assertInertia(fn (Assert $page) => $page->where('attachmentsOn', false)->where('rows.0.attachments', []));
    expect($this->orgContext()->run($this->org->id, fn (): int => DB::table('app.transaction_attachments')->whereNull('removed_at')->count()))->toBe(1);
});

it('la copia di sicurezza ha l\'elenco degli allegati e i file in chiaro, anche a funzione spenta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $tx = attachExpense('Vele nuove');
        $s = app(TransactionAttachments::class);
        $s->add($tx, [attachPdf('fattura vele.pdf', '%PDF-1.4 fattura delle vele')]);
        $s->add($tx, [attachPdf('tolto.pdf', '%PDF-1.4 tolto')]);
        $s->remove((string) DB::table('app.transaction_attachments')->where('file_sha256', hash('sha256', '%PDF-1.4 tolto'))->value('id'));
    });
    config(['saas.ledger_attachments.enabled' => false]);

    $files = zipContents(downloadFullExport($this->owner));
    $csv = $files['Dati per il programma/contabilita/allegati-prima-nota.csv'] ?? '';
    expect($csv)->toContain('fattura vele.pdf')->toContain('tolto.pdf')->toContain('Vele nuove')->toContain(hash('sha256', '%PDF-1.4 fattura delle vele'));

    $dir = 'Documenti leggibili/Anno fiscale '.now()->format('Y').'/Allegati della prima nota/';
    $readable = array_values(array_filter(array_keys($files), static fn (string $n): bool => str_starts_with($n, $dir)));
    expect($readable)->toHaveCount(1)->and($readable[0])->toContain('Vele nuove - fattura vele.pdf')
        ->and($files[$readable[0]])->toBe('%PDF-1.4 fattura delle vele');
});
