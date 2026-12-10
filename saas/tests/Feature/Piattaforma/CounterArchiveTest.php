<?php

declare(strict_types=1);

use App\Modules\Piattaforma\Usage\CounterArchive;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/StaffHelpers.php';

/*
 * Conservazione dei conteggi d'uso: 24 mesi nel database, altri 24 in CSV cifrato, poi niente; oltre il tetto i mesi più
 * vecchi passano prima. Il comando usa la connessione del proprietario, fuori dalla transazione della prova.
 */

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/conteggi-'.bin2hex(random_bytes(6));
    config(['saas.product_counters.archive_dir' => $this->dir]);
    $this->owner = DB::connection('pgsql_owner');
    $this->owner->table('core.product_counters')->delete();
    $this->add = fn (string $day, int $count = 1, string $event = 'login', string $detail = '') => $this->owner->table('core.product_counters')->insert(compact('day', 'event', 'detail', 'count'));
    $this->days = fn (): array => $this->owner->table('core.product_counters')->orderBy('day')->pluck('day')->all();
    $this->travelTo('2030-06-15 12:00:00');
});

afterEach(function (): void {
    $this->owner->table('core.product_counters')->delete();
    File::deleteDirectory($this->dir);
});

it('passa in CSV cifrato solo i mesi oltre i 24 e li toglie dal database', function (): void {
    ($this->add)('2028-05-03', 7);
    ($this->add)('2028-05-31', 2, 'module_enabled', 'site');
    ($this->add)('2028-06-01', 4);
    ($this->add)('2030-06-15', 9);

    Artisan::call('saas:usage:archive');
    expect(Artisan::output())->toContain('mesi passati in CSV 1 (per il tetto 0); CSV scaduti cancellati 0')
        ->and(($this->days)())->toBe(['2028-06-01', '2030-06-15'])
        ->and(app(CounterArchive::class)->months())->toBe(['2028-05'])
        ->and(app(CounterArchive::class)->read('2028-05'))->toBe(CounterArchive::HEADER."\r\n\"2028-05-03\";\"login\";\"\";\"7\"\r\n\"2028-05-31\";\"module_enabled\";\"site\";\"2\"\r\n")
        ->and((string) file_get_contents($this->dir.'/conteggi-2028-05.csv.enc'))->not->toContain('login')
        ->and(fileperms($this->dir.'/conteggi-2028-05.csv.enc') & 0777)->toBe(0600);

    Artisan::call('saas:usage:archive');
    expect(Artisan::output())->toContain('mesi passati in CSV 0');
});

it('cancella i CSV oltre i 48 mesi', function (): void {
    ($this->add)('2026-05-20');
    ($this->add)('2026-06-20');

    Artisan::call('saas:usage:archive');
    expect(Artisan::output())->toContain('mesi passati in CSV 2 (per il tetto 0); CSV scaduti cancellati 1')
        ->and(app(CounterArchive::class)->months())->toBe(['2026-06'])->and(($this->days)())->toBe([]);
});

it('oltre il tetto passa prima i mesi più vecchi, mai quello in corso', function (): void {
    ($this->add)('2030-04-10');
    ($this->add)('2030-05-10');
    ($this->add)('2030-06-10');
    expect(app(CounterArchive::class)->bytes())->toBeGreaterThan(0);

    config(['saas.product_counters.max_mb' => 0]);
    Artisan::call('saas:usage:archive');
    expect(Artisan::output())->toContain('mesi passati in CSV 2 (per il tetto 2)')
        ->and(($this->days)())->toBe(['2030-06-10'])->and(app(CounterArchive::class)->months())->toBe(['2030-05', '2030-04']);
});

it('se il CSV non si scrive le righe restano nel database', function (): void {
    ($this->add)('2028-01-10');
    file_put_contents($this->dir, 'un file al posto della cartella');

    expect(fn () => @app(CounterArchive::class)->run(now()->toImmutable()))->toThrow(Exception::class)
        ->and(($this->days)())->toBe(['2028-01-10']);
    unlink($this->dir);
});

it('lo staff scarica un mese dall\'archivio, gli altri no', function (): void {
    ($this->add)('2028-05-03', 7);
    Artisan::call('saas:usage:archive');
    $this->travelBack(); // le sessioni dello staff usano anche l'orario del database

    $this->get('/saas/admin/conteggi/archivio/2028-05')->assertRedirect();
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));
    $this->get('/saas/admin/conteggi')->assertOk()->assertSee('2028-05');
    expect($this->get('/saas/admin/conteggi/archivio/2028-05')->assertOk()->getContent())->toContain('"2028-05-03";"login";"";"7"');
    $this->get('/saas/admin/conteggi/archivio/2028-04')->assertNotFound();
});
