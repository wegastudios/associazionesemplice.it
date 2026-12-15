<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAsset;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creazione, cambio di nome e cancellazione dei siti dell'associazione corrente (saas/docs/SITI.md). Ogni sito è un
 * add-on: i siti ammessi sono la quantità comprata del pacchetto site (limite «sites» dei diritti).
 */
final readonly class SiteService
{
    public function __construct(private OrgContext $context, private Entitlements $entitlements, private SiteNames $names, private PublishedIndex $index, private SiteAssets $assets, private SiteModules $modules) {}

    /** @throws SiteError */
    public function create(string $label, Profile $profile, string $name): Site
    {
        $orgId = $this->context->require()->id;
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 120) {
            throw new SiteError('Dai al sito un nome interno di al massimo 120 caratteri.');
        }
        $allowed = $this->allowed($orgId);
        if (Site::query()->count() >= $allowed) {
            throw new SiteError($allowed === 1
                ? 'Il tuo piano comprende un solo sito. Per aggiungerne altri servono altri siti nel piano.'
                : "Il tuo piano comprende {$allowed} siti, e sono già tutti creati. Per aggiungerne altri servono altri siti nel piano.");
        }

        return DB::connection($this->context->require()->connection)->transaction(function () use ($orgId, $label, $profile, $name): Site {
            $site = new Site(['label' => $label, 'profile' => $profile->value, 'subdomain' => $name, 'wizard' => StructurePlanner::initial()]);
            $site->id = Str::uuid7()->toString();
            $this->names->reserve($name, $orgId, $site->id);
            $site->save();

            return $site;
        });
    }

    /**
     * Cambia l'indirizzo: una volta ogni 12 mesi, solo se il nuovo è libero; il vecchio si libera subito, senza rimando.
     *
     * @throws SiteError
     */
    public function rename(Site $site, string $name): Site
    {
        if ($name === $site->subdomain) {
            return $site;
        }
        $last = $site->subdomain_changed_at;
        if ($last !== null && $last->addMonths(SiteNames::BLOCK_MONTHS)->isFuture()) {
            throw new SiteError('L\'indirizzo si può cambiare una volta l\'anno: potrai farlo dal '.$last->addMonths(SiteNames::BLOCK_MONTHS)->format('d/m/Y').'.');
        }
        $this->names->reserve($name, $this->context->require()->id, $site->id);
        $old = $site->subdomain;
        $site->subdomain = $name;
        $site->subdomain_changed_at = now()->toImmutable();
        $site->save();
        $this->names->free($old, $site->id);
        if ($site->status === 'published') {
            $this->index->rename($site->id, $name);
        }

        return $site;
    }

    /** L'indirizzo proprio verificato dell'associazione (quello dell'area soci), se c'è. */
    public function ownDomain(): ?string
    {
        $domain = DB::connection('pgsql')->table('core.org_domains')->where('org_id', $this->context->require()->id)->where('state', 'active')->value('domain');

        return is_string($domain) ? $domain : null;
    }

    /**
     * Il sito risponde anche sull'indirizzo proprio verificato dell'associazione (uno solo per associazione: va a un sito solo).
     *
     * @throws SiteError
     */
    public function useOwnDomain(Site $site, bool $use): Site
    {
        if (! $use) {
            $site->custom_domain = null;
        } else {
            $domain = $this->ownDomain();
            if ($domain === null) {
                throw new SiteError('Per usare un indirizzo tuo devi prima collegarlo e verificarlo (area soci → indirizzo personalizzato).');
            }
            if (Site::query()->where('custom_domain', $domain)->where('id', '!=', $site->id)->exists()) {
                throw new SiteError('Questo indirizzo è già usato da un altro tuo sito: toglilo da lì prima.');
            }
            $site->custom_domain = $domain;
        }
        $site->save();
        if ($site->status === 'published') {
            $this->index->setDomain($site->id, $site->custom_domain);
        }

        return $site;
    }

    /** Cancella il sito con le sue versioni e i suoi file; il suo nome resta bloccato 12 mesi. */
    public function delete(Site $site): void
    {
        $name = $site->subdomain;
        foreach (SiteAsset::query()->where('site_id', $site->id)->get() as $asset) {
            $this->assets->purge($asset);
        }
        $this->index->remove($site->id);
        $this->modules->purgeSite($site->org_id, $site->id);
        $site->delete();
        $this->names->release($name, $site->id);
    }

    /** Quanti siti ammette il piano: la quantità comprata del pacchetto (almeno uno se manca l'indicazione). */
    public function allowed(string $orgId): int
    {
        $limit = $this->entitlements->for($orgId)->limit(Package::Site, 'sites');

        return is_int($limit) && $limit > 0 ? $limit : 1;
    }
}
