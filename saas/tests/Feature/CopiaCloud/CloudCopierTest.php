<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Contabilita\Models\Account;
use App\Modules\CopiaCloud\Destinations\CloudDestination;
use App\Modules\CopiaCloud\Destinations\CloudException;
use App\Modules\CopiaCloud\Destinations\CloudFailure;
use App\Modules\CopiaCloud\Destinations\CloudFile;
use App\Modules\CopiaCloud\Models\CloudConnection;
use App\Modules\CopiaCloud\Models\CloudCopy;
use App\Modules\CopiaCloud\Services\CloudCopier;
use App\Modules\Core\Contracts\CopyableDocument;
use App\Modules\Core\Contracts\CopyableDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Motore della copia nel cloud (docs/COPIA_CLOUD.md): solo in uscita, niente doppioni, dati sensibili esclusi di partenza,
 * tentativi ripetuti, fermo quando il permesso è scaduto, token cifrato. Destinazione e documenti finti.
 */

final class FakeCloudDocs implements CopyableDocuments
{
    /** @var array<string, CopyableDocument> */
    public static array $docs = [];

    public function key(): string
    {
        return 'prova';
    }

    public function folder(): string
    {
        return 'Documenti di prova';
    }

    public function documents(): iterable
    {
        return array_values(self::$docs);
    }

    public function fetchTo(string $id, string $targetPath): ?string
    {
        file_put_contents($targetPath, 'contenuto '.$id);

        return 'scontrino.pdf';
    }
}

final class FakeCloud implements CloudDestination
{
    /** @var list<CloudFile> */
    public static array $files = [];

    /** @var list<string> */
    public static array $contents = [];

    public static ?CloudFailure $failure = null;

    public function provider(): string
    {
        return 'finto';
    }

    public function label(): string
    {
        return 'Cloud finto';
    }

    public function upload(CloudConnection $connection, CloudFile $file): string
    {
        self::$files[] = $file;
        self::$contents[] = (string) file_get_contents($file->localPath);
        if (self::$failure !== null) {
            throw new CloudException(self::$failure);
        }

        return 'remoto-'.count(self::$files);
    }
}

function cloudDoc(string $id, string $content = 'a', bool $sensitive = false): void
{
    FakeCloudDocs::$docs[$id] = new CopyableDocument($id, hash('sha256', $content), CarbonImmutable::parse('2001-05-10'), 'application/pdf', $sensitive);
}

beforeEach(function (): void {
    FakeCloudDocs::$docs = [];
    FakeCloud::$files = [];
    FakeCloud::$contents = [];
    FakeCloud::$failure = null;
    app()->tag([FakeCloudDocs::class], CopyableDocuments::TAG);
    app()->tag([FakeCloud::class], CloudDestination::TAG);
    $this->org = $this->createOrg('Circolo Velico Lario');
    $this->connect = fn () => $this->orgContext()->run($this->org->id, fn () => CloudConnection::query()->create(['provider' => 'finto', 'state' => 'active', 'token' => ['refresh_token' => 'segretissimo']]));
    $this->copy = fn (int $limit = 100): array => $this->orgContext()->run($this->org->id, fn (): array => app(CloudCopier::class)->run($limit));
    $this->state = fn (): string => $this->orgContext()->run($this->org->id, fn (): string => CloudConnection::query()->sole()->state);
});

it('copia una volta sola, ricopia solo ciò che è cambiato e non lascia file in chiaro', function (): void {
    ($this->connect)();
    cloudDoc('a');
    cloudDoc('b');

    expect(($this->copy)())->toBe(['copied' => 2, 'failed' => 0, 'stopped' => null])
        ->and(($this->copy)()['copied'])->toBe(0)
        ->and(FakeCloud::$contents)->toBe(['contenuto a', 'contenuto b'])
        ->and(FakeCloud::$files[0]->folders)->toBe(['Associazione Semplice', 'Senza anno fiscale', 'Documenti di prova'])
        ->and(FakeCloud::$files[0]->name)->toStartWith('2001-05-10 - scontrino (')->toEndWith(').pdf')
        ->and(FakeCloud::$files[0]->name)->not->toBe(FakeCloud::$files[1]->name)
        ->and(is_file(FakeCloud::$files[0]->localPath))->toBeFalse();

    cloudDoc('a', 'cambiato');
    unset(FakeCloudDocs::$docs['b']);
    expect(($this->copy)()['copied'])->toBe(1)->and(FakeCloud::$files[2]->key)->not->toBe(FakeCloud::$files[0]->key);
    $this->orgContext()->run($this->org->id, function (): void {
        expect(CloudCopy::query()->count())->toBe(2)
            ->and(DB::table('audit.log')->where('action', 'cloud.documents_copied')->count())->toBe(2);
    });
});

it('lascia fuori i dati sensibili finché l\'associazione non li include', function (): void {
    ($this->connect)();
    cloudDoc('certificato', sensitive: true);
    expect(($this->copy)()['copied'])->toBe(0)->and(FakeCloud::$files)->toBe([]);

    $this->orgContext()->run($this->org->id, fn () => CloudConnection::query()->sole()->update(['include_sensitive' => true]));
    expect(($this->copy)()['copied'])->toBe(1);
});

it('riprova più tardi il file rifiutato e rispetta il limite del giro', function (): void {
    ($this->connect)();
    cloudDoc('a');
    FakeCloud::$failure = CloudFailure::File;
    expect(($this->copy)())->toBe(['copied' => 0, 'failed' => 1, 'stopped' => null]);

    FakeCloud::$failure = null;
    expect(($this->copy)()['copied'])->toBe(0);
    $this->travel(61)->minutes();
    expect(($this->copy)()['copied'])->toBe(1);

    cloudDoc('b');
    cloudDoc('c');
    expect(($this->copy)(1)['copied'])->toBe(1)->and(($this->copy)(1)['copied'])->toBe(1)->and(($this->copy)(1)['copied'])->toBe(0);
});

it('si ferma con il permesso scaduto, aspetta un giorno con lo spazio finito, riprova subito se il servizio non risponde', function (): void {
    ($this->connect)();
    cloudDoc('a');
    cloudDoc('b');

    FakeCloud::$failure = CloudFailure::Unavailable;
    expect(($this->copy)()['stopped'])->toBe('unavailable')->and(($this->state)())->toBe('active')->and(FakeCloud::$files)->toHaveCount(1);

    FakeCloud::$failure = CloudFailure::Full;
    expect(($this->copy)()['stopped'])->toBe('full')->and(($this->state)())->toBe('full')->and(($this->copy)()['stopped'])->toBeNull()
        ->and(FakeCloud::$files)->toHaveCount(2);
    $this->travel(25)->hours();

    FakeCloud::$failure = CloudFailure::Reconnect;
    expect(($this->copy)()['stopped'])->toBe('reconnect')->and(($this->state)())->toBe('reconnect');
    $this->travel(25)->hours();
    FakeCloud::$failure = null;
    expect(($this->copy)()['copied'])->toBe(0)->and(FakeCloud::$files)->toHaveCount(3);
});

it('a interruttore spento il giro non copia niente; acceso copia', function (): void {
    ($this->connect)();
    cloudDoc('a');
    config(['saas.cloud_copy.enabled' => false]);
    Artisan::call('saas:cloud:copy');
    expect(FakeCloud::$files)->toBe([])->and(Artisan::output())->toContain('enti 0');

    app()->forgetScopedInstances();
    config(['saas.cloud_copy.enabled' => true]);
    Artisan::call('saas:cloud:copy');
    expect(Artisan::output())->toContain('documenti copiati 1')->and(FakeCloud::$files)->toHaveCount(1);
});

it('tiene il token cifrato e separato per associazione', function (): void {
    ($this->connect)();
    $raw = $this->orgContext()->run($this->org->id, fn (): array => (array) DB::table('app.cloud_connections')->first(['provider', DB::raw("encode(token_enc, 'escape') as token")]));
    expect($raw['token'])->toBeString()->not->toBe('')->not->toContain('segretissimo');
    $this->orgContext()->run($this->org->id, fn () => expect(CloudConnection::query()->sole()->token)->toBe(['refresh_token' => 'segretissimo']));

    $other = $this->createOrg('Coro Beta');
    $this->orgContext()->run($other->id, fn () => expect(DB::table('app.cloud_connections')->count())->toBe(0));
});

it('mette il documento nella cartella del suo anno fiscale', function (): void {
    $d = static fn (string $s): CarbonImmutable => CarbonImmutable::parse($s);
    $years = [['starts' => $d('2025-01-01'), 'ends' => $d('2025-12-31'), 'closed' => null], ['starts' => $d('2026-09-01'), 'ends' => $d('2027-08-31'), 'closed' => null]];

    expect(CloudCopier::yearFolder($d('2025-12-31'), $years))->toBe('Anno fiscale 2025')
        ->and(CloudCopier::yearFolder($d('2027-01-10'), $years))->toBe('Anno fiscale 2026-2027')
        ->and(CloudCopier::yearFolder($d('2026-03-01'), $years))->toBe('Senza anno fiscale');
});

it('copia in chiaro un allegato vero della prima nota', function (): void {
    config(['saas.ledger_attachments.enabled' => true]);
    ($this->connect)();
    $this->orgContext()->run($this->org->id, function (): void {
        $ledger = app(Ledger::class);
        $tx = $ledger->recordExpense(new Expense(now()->toDateString(), Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), 4250, null, 'Corde e moschettoni'));
        app(TransactionAttachments::class)->add($tx, [UploadedFile::fake()->createWithContent('scontrino.pdf', '%PDF-1.4 scontrino')]);
    });

    expect(($this->copy)()['copied'])->toBe(1)
        ->and(FakeCloud::$contents)->toBe(['%PDF-1.4 scontrino'])
        ->and(FakeCloud::$files[0]->folders[2])->toBe('Allegati della prima nota')
        ->and(FakeCloud::$files[0]->name)->toContain('scontrino');
    Storage::disk('org_files')->deleteDirectory('/');
});
