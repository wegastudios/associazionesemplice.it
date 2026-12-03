<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteVersion;
use App\Modules\Sito\Spec\SpecValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pubblica, ritira e riporta indietro un sito (saas/docs/SITI.md). Pubblicare salva una copia numerata della bozza e mette
 * il sito nell'indice centrale; testi e immagini restano quelli di quella copia, mentre eventi e corsi si leggono dal vivo
 * a ogni visita. Ritirare lo toglie dall'indice senza cancellare nulla; tornare indietro riporta una vecchia copia in bozza.
 */
final readonly class PublishService
{
    /** Quante copie si tengono per sito: le più vecchie (non in linea) si tolgono. */
    public const KEEP_VERSIONS = 30;

    public function __construct(private OrgContext $context, private SiteEditor $editor, private PublishedIndex $index) {}

    /** @throws SiteError */
    public function publish(Site $site, string $orgName, ?string $note = null, ?string $by = null): SiteVersion
    {
        $spec = $this->editor->draft($site, $orgName);
        if (SpecValidator::validate($spec) !== []) {
            throw new SiteError('La bozza non è valida e non si può pubblicare: correggi i testi o riscrivi il sito.');
        }
        $orgId = $this->context->require()->id;

        return DB::connection($this->context->require()->connection)->transaction(function () use ($site, $spec, $note, $by, $orgId): SiteVersion {
            $last = SiteVersion::query()->where('site_id', $site->id)->max('number');
            $version = new SiteVersion(['site_id' => $site->id, 'number' => (is_numeric($last) ? (int) $last : 0) + 1, 'spec' => $spec, 'note' => $note !== null ? mb_substr(trim($note), 0, 255) : null, 'created_by' => $by]);
            $version->id = Str::uuid7()->toString();
            $version->save();
            $site->published_version_id = $version->id;
            $site->status = 'published';
            $site->save();
            $this->index->put($site->id, $orgId, $site->subdomain, $site->custom_domain);
            $this->prune($site);

            return $version;
        });
    }

    /** Toglie il sito dal pubblico: bozza e copie restano. */
    public function unpublish(Site $site): void
    {
        DB::connection($this->context->require()->connection)->transaction(function () use ($site): void {
            $site->status = 'offline';
            $site->save();
            $this->index->remove($site->id);
        });
    }

    /**
     * Riporta in bozza una vecchia copia (non cambia il sito in linea finché non si pubblica di nuovo).
     *
     * @throws SiteError
     */
    public function restore(Site $site, string $versionId): void
    {
        $version = SiteVersion::query()->where('site_id', $site->id)->where('id', $versionId)->first();
        if ($version === null) {
            throw new SiteError('Versione non trovata.');
        }
        $site->draft_spec = $version->spec;
        $site->save();
    }

    /** @return list<array{id: string, number: int, note: string|null, created_at: string, live: bool}> */
    public function versions(Site $site): array
    {
        $out = [];
        foreach (SiteVersion::query()->where('site_id', $site->id)->orderByDesc('number')->get() as $v) {
            $out[] = [
                'id' => $v->id, 'number' => $v->number, 'note' => $v->note, 'created_at' => $v->created_at->toIso8601String(), 'live' => $v->id === $site->published_version_id,
            ];
        }

        return $out;
    }

    /** Tiene le ultime KEEP_VERSIONS copie e quella in linea. */
    private function prune(Site $site): void
    {
        $ids = SiteVersion::query()->where('site_id', $site->id)->orderByDesc('number')->skip(self::KEEP_VERSIONS)->pluck('id')->all();
        $ids = array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== $site->published_version_id));
        if ($ids !== []) {
            SiteVersion::query()->whereIn('id', $ids)->delete();
        }
    }
}
