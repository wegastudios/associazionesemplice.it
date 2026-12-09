<?php

declare(strict_types=1);

use App\Modules\Sito\Contracts\ModerationError;
use App\Modules\Sito\Contracts\SiteModeration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Moderazione dello staff: elenco dei siti pubblicati, sospensione per sito o per associazione, segnalazioni.
beforeEach(function (): void {
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->s1 = Str::uuid7()->toString();
    $this->s2 = Str::uuid7()->toString();
    $this->s3 = Str::uuid7()->toString();
    foreach ([[$this->s1, $this->alfa->id, 'alfa-uno'], [$this->s2, $this->alfa->id, 'alfa-due'], [$this->s3, $this->beta->id, 'beta']] as [$site, $org, $name]) {
        DB::connection('pgsql')->table('core.published_sites')->insert(['site_id' => $site, 'org_id' => $org, 'subdomain' => $name]);
    }
    $this->mod = app(SiteModeration::class);
});

it('elenca i siti pubblicati di tutte le associazioni con nome, indirizzo e stato', function (): void {
    $sites = $this->mod->sites();

    expect($sites)->toHaveCount(3)
        ->and($sites[0]['org_name'])->toBe('Circolo Alfa')
        ->and($sites[0]['url'])->toBe('https://alfa-due.associazionesemplice.it')
        ->and($sites[0]['suspended'])->toBeFalse()
        ->and($sites[0]['reason'])->toBeNull()
        ->and($sites[0]['reports'])->toBe(0)
        ->and(array_column($sites, 'subdomain'))->toBe(['alfa-due', 'alfa-uno', 'beta']);
});

it('sospende un solo sito con il motivo e lo riattiva', function (): void {
    $this->mod->suspend($this->alfa->id, $this->s1, 'Contenuto non conforme');

    $sites = collect($this->mod->sites())->keyBy('subdomain');
    expect($sites['alfa-uno']['suspended'])->toBeTrue()
        ->and($sites['alfa-uno']['reason'])->toBe('Contenuto non conforme')
        ->and($sites['alfa-uno']['suspended_at'])->not->toBeNull()
        ->and($sites['alfa-due']['suspended'])->toBeFalse()
        ->and($this->mod->isSuspended($this->alfa->id, $this->s1))->toBeTrue()
        ->and($this->mod->isSuspended($this->alfa->id, $this->s2))->toBeFalse()
        ->and($this->mod->isSuspended($this->alfa->id))->toBeTrue()
        ->and($this->mod->isSuspended($this->beta->id))->toBeFalse();

    $this->mod->resume($this->alfa->id, $this->s1);
    expect($this->mod->isSuspended($this->alfa->id, $this->s1))->toBeFalse()->and($this->mod->isSuspended($this->alfa->id))->toBeFalse();
});

it('senza sito sospende tutti i siti dell\'associazione e solo i suoi', function (): void {
    $this->mod->suspend($this->alfa->id, null, 'Segnalazioni ripetute');

    expect($this->mod->isSuspended($this->alfa->id, $this->s1))->toBeTrue()
        ->and($this->mod->isSuspended($this->alfa->id, $this->s2))->toBeTrue()
        ->and($this->mod->isSuspended($this->beta->id, $this->s3))->toBeFalse()
        ->and(collect($this->mod->sites())->where('suspended', true)->pluck('subdomain')->all())->toBe(['alfa-due', 'alfa-uno']);

    $this->mod->resume($this->alfa->id, null);
    expect($this->mod->isSuspended($this->alfa->id, $this->s2))->toBeFalse();
});

it('rifiuta il motivo vuoto o troppo lungo, il doppio e gli indirizzi sconosciuti', function (): void {
    expect(fn () => $this->mod->suspend($this->alfa->id, $this->s1, '   '))->toThrow(ModerationError::class)
        ->and(fn () => $this->mod->suspend($this->alfa->id, $this->s1, str_repeat('a', 501)))->toThrow(ModerationError::class)
        ->and(fn () => $this->mod->suspend($this->alfa->id, $this->s3, 'Altro'))->toThrow(ModerationError::class, 'non trovato')
        ->and(fn () => $this->mod->suspend($this->alfa->id, 'non-un-uuid', 'Altro'))->toThrow(ModerationError::class)
        ->and(fn () => $this->mod->resume($this->alfa->id, $this->s1))->toThrow(ModerationError::class, 'Non è sospeso');

    $this->mod->suspend($this->alfa->id, $this->s1, 'Primo');
    expect(fn () => $this->mod->suspend($this->alfa->id, $this->s1, 'Secondo'))->toThrow(ModerationError::class, 'già sospeso');
});

it('le segnalazioni aperte arrivano dalla più recente e contano per sito', function (): void {
    expect($this->mod->reports())->toBe([]);

    $old = Str::uuid7()->toString();
    $new = Str::uuid7()->toString();
    DB::connection('pgsql')->table('core.site_reports')->insert([
        ['id' => $old, 'org_id' => $this->alfa->id, 'site_id' => $this->s1, 'url' => 'https://alfa-uno.associazionesemplice.it/chi-siamo', 'title' => 'Chi siamo', 'note' => 'Testo offensivo', 'reported_at' => now()->subDay(), 'handled_at' => null],
        ['id' => $new, 'org_id' => $this->alfa->id, 'site_id' => $this->s1, 'url' => 'https://alfa-uno.associazionesemplice.it/', 'title' => 'Home', 'note' => 'Spam', 'reported_at' => now(), 'handled_at' => null],
        ['id' => Str::uuid7()->toString(), 'org_id' => $this->beta->id, 'site_id' => $this->s3, 'url' => 'https://beta.associazionesemplice.it/', 'title' => 'Home', 'note' => 'Già gestita', 'reported_at' => now(), 'handled_at' => now()],
    ]);

    $reports = $this->mod->reports();
    expect($reports)->toHaveCount(2)
        ->and(array_column($reports, 'id'))->toBe([$new, $old])
        ->and($reports[0]['site_id'])->toBe($this->s1)
        ->and(collect($this->mod->sites())->keyBy('subdomain')['alfa-uno']['reports'])->toBe(2)
        ->and(collect($this->mod->sites())->keyBy('subdomain')['beta']['reports'])->toBe(0);
});

it('segna gestita una segnalazione: sparisce dalle aperte e dal conto; una volta sola', function (): void {
    $id = Str::uuid7()->toString();
    DB::connection('pgsql')->table('core.site_reports')->insert(['id' => $id, 'org_id' => $this->alfa->id, 'site_id' => $this->s1, 'url' => 'https://alfa-uno.associazionesemplice.it/', 'title' => 'Home', 'note' => 'Spam', 'reported_at' => now(), 'handled_at' => null]);
    expect($this->mod->reports())->toHaveCount(1);

    $this->mod->markHandled($id);

    expect($this->mod->reports())->toBe([])
        ->and(collect($this->mod->sites())->keyBy('subdomain')['alfa-uno']['reports'])->toBe(0)
        ->and(DB::connection('pgsql')->table('core.site_reports')->where('id', $id)->value('handled_at'))->not->toBeNull();
    expect(fn () => $this->mod->markHandled($id))->toThrow(ModerationError::class)
        ->and(fn () => $this->mod->markHandled('non-un-uuid'))->toThrow(ModerationError::class)
        ->and(fn () => $this->mod->markHandled(Str::uuid7()->toString()))->toThrow(ModerationError::class);
});
