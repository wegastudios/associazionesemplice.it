<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Sito\Contracts\SiteModeration;
use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteVersion;
use App\Modules\Sito\Services\SiteEditor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Serve il sito pubblicato sul sottodominio, senza sessione né cookie. L'associazione si riconosce dall'indice centrale
 * dei siti in linea (core.published_sites), non dal suo nome: i sottodomini che non sono di un sito rispondono 404.
 * Il sito si ricostruisce dalla copia pubblicata con i contenuti vivi (eventi, corsi) e si tiene in cache pochi minuti.
 */
final readonly class PublicSiteController
{
    public const CACHE_SECONDS = 120;

    private const TYPES = ['html' => 'text/html; charset=UTF-8', 'css' => 'text/css; charset=UTF-8', 'txt' => 'text/plain; charset=UTF-8', 'xml' => 'application/xml; charset=UTF-8'];

    /** Il sito vive accanto all'area soci: niente script, niente moduli, niente cornici, solo risorse sue. */
    private const SECURITY = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy' => "default-src 'self'; script-src 'none'; style-src 'self'; img-src 'self' data:; font-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
    ];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Entitlements $entitlements,
        private SiteEditor $editor,
        private SiteModeration $moderation,
        private AddOns $addOns,
    ) {}

    public function show(string $site, ?string $path = null): Response
    {
        $row = $this->db->connection('pgsql')->table('core.published_sites as p')->join('core.orgs as o', 'o.id', '=', 'p.org_id')
            ->where('p.subdomain', $site)->where('o.status', 'active')->whereNull('o.deleted_at')->first(['p.site_id', 'p.org_id', 'o.name']);
        if ($row === null || ! is_string($row->site_id ?? null) || ! is_string($row->org_id ?? null)) {
            abort(404);
        }
        $siteId = $row->site_id;
        $orgId = $row->org_id;
        $orgName = is_string($row->name ?? null) ? $row->name : '';
        if ($this->moderation->isSuspended($orgId, $siteId)) {
            return new Response('<!doctype html><meta charset="utf-8"><title>Sito non disponibile</title><p>Questo sito non è al momento disponibile.</p>', 503, [
                'Content-Type' => self::TYPES['html'], 'Cache-Control' => 'no-store', 'Retry-After' => '3600', ...self::SECURITY,
            ]);
        }
        if (! $this->addOns->enabled(Feature::Site, $orgId) || ! $this->entitlements->for($orgId)->has(Package::Site)) {
            abort(404);
        }
        $files = $this->context->run($orgId, fn (): ?array => $this->files($siteId, $orgId, $orgName, self::baseUrl($site)));
        $key = $this->key($path);
        if ($files === null || ! isset($files[$key])) {
            abort(404);
        }
        $ext = pathinfo($key, PATHINFO_EXTENSION);

        return new Response($files[$key], 200, [
            'Content-Type' => self::TYPES[$ext] ?? 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age='.self::CACHE_SECONDS,
            ...self::SECURITY,
        ]);
    }

    /** L'indirizzo pubblico del sito, per sitemap e canonical. */
    private static function baseUrl(string $subdomain): string
    {
        $domain = config('saas.members_domain');

        return 'https://'.$subdomain.'.'.(is_string($domain) && $domain !== '' ? $domain : 'associazionesemplice.it');
    }

    /** «» → index.html, «chi-siamo» e «chi-siamo/» → chi-siamo/index.html, «assets/site.css» resta com'è. */
    private function key(?string $path): string
    {
        $path = trim($path ?? '', '/');
        if ($path === '') {
            return 'index.html';
        }

        return str_contains(basename($path), '.') ? $path : $path.'/index.html';
    }

    /** @return array<string, string>|null null se il sito non è in linea */
    private function files(string $siteId, string $orgId, string $orgName, string $baseUrl): ?array
    {
        $site = Site::query()->find($siteId);
        if ($site === null || $site->status !== 'published' || $site->published_version_id === null) {
            return null;
        }
        $versionId = $site->published_version_id;

        /** @var array<string, string> */
        return Cache::remember('site-files:'.$versionId, self::CACHE_SECONDS, function () use ($versionId, $orgId, $orgName, $baseUrl): array {
            $version = SiteVersion::query()->findOrFail($versionId);

            return (new SiteGenerator(null, $baseUrl))->generate($version->spec, $this->editor->identity($orgName), $this->editor->content($orgId));
        });
    }
}
