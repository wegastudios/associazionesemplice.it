<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteVersion;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Facades\DB;

// Pubblicazione: copie numerate, indice centrale, ritiro, ritorno a una vecchia versione.
function publishedRows(): array
{
    return DB::connection('pgsql')->table('core.published_sites')->pluck('subdomain')->all();
}

beforeEach(function (): void {
    config(['saas.site.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 3]], null, null, 'media');
        }
    });
    $this->orgContext()->enter($this->alfa->id);
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-pubblica');
    $this->pub = app(PublishService::class);
});

it('pubblica: salva la copia numerata, mette il sito in linea e nell\'indice centrale', function (): void {
    $v1 = $this->pub->publish($this->site, 'Circolo Alfa', 'Prima uscita');
    app(SiteEditor::class)->setText($this->site, 'Circolo Alfa', 'home', 'chi-siamo', 'title', 'Testo nuovo');
    $v2 = $this->pub->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');

    $fresh = Site::query()->findOrFail($this->site->id);
    expect($v1->number)->toBe(1)->and($v2->number)->toBe(2)
        ->and($fresh->status)->toBe('published')->and($fresh->published_version_id)->toBe($v2->id)
        ->and(publishedRows())->toBe(['alfa-pubblica'])
        ->and(array_column($this->pub->versions($fresh), 'live'))->toBe([true, false])
        ->and($v1->note)->toBe('Prima uscita');
});

it('ritira dal pubblico senza cancellare e ripristina una vecchia copia in bozza', function (): void {
    $v1 = $this->pub->publish($this->site, 'Circolo Alfa');
    app(SiteEditor::class)->setText($this->site, 'Circolo Alfa', 'home', 'chi-siamo', 'title', 'Cambiato');
    $this->pub->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');

    $this->pub->unpublish(Site::query()->findOrFail($this->site->id));
    expect(publishedRows())->toBe([])->and(Site::query()->findOrFail($this->site->id)->status)->toBe('offline')->and(SiteVersion::query()->count())->toBe(2);

    $this->pub->restore(Site::query()->findOrFail($this->site->id), $v1->id);
    expect(Site::query()->findOrFail($this->site->id)->draft_spec)->toEqual($v1->spec)
        ->and(fn () => $this->pub->restore($this->site, '019b0000-0000-7000-8000-000000000000'))->toThrow(SiteError::class);
});

it('rifiuta una bozza non valida', function (): void {
    DB::connection($this->orgContext()->require()->connection)->statement("UPDATE sites.sites SET draft_spec = '{\"version\": 1, \"pages\": []}'::jsonb WHERE id = ?", [$this->site->id]);

    expect(fn () => $this->pub->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa'))->toThrow(SiteError::class)
        ->and(publishedRows())->toBe([]);
});

it('cambio di indirizzo e cancellazione si riflettono sull\'indice', function (): void {
    $this->pub->publish($this->site, 'Circolo Alfa');
    app(SiteService::class)->rename(Site::query()->findOrFail($this->site->id), 'alfa-nuovo');
    expect(publishedRows())->toBe(['alfa-nuovo']);

    app(SiteService::class)->delete(Site::query()->findOrFail($this->site->id));
    expect(publishedRows())->toBe([]);
});

it('tiene le ultime 30 copie e quella in linea', function (): void {
    for ($i = 0; $i < PublishService::KEEP_VERSIONS + 3; $i++) {
        $this->pub->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');
    }

    expect(SiteVersion::query()->count())->toBe(PublishService::KEEP_VERSIONS)
        ->and(SiteVersion::query()->min('number'))->toBe(4);
});
