<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Consent\ConsentBundle;
use App\Modules\Sito\Consent\ServiceCategory;
use App\Modules\Sito\Contracts\SiteContent;
use App\Modules\Sito\Contracts\SiteModeration;
use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteVersion;
use App\Modules\Sito\Services\SiteAssets;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteModules;
use App\Modules\Sito\Services\SiteServices;
use App\Modules\Sito\Services\SiteStats;
use App\Modules\VitaAssociativa\Contracts\PublicLife;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Serve il sito pubblicato sul sottodominio, senza sessione né cookie. L'associazione si riconosce dall'indice centrale
 * dei siti in linea (core.published_sites), non dal suo nome: i sottodomini che non sono di un sito rispondono 404.
 * Il sito si ricostruisce dalla copia pubblicata con i contenuti vivi (eventi, corsi) e si tiene in cache pochi minuti.
 */
final readonly class PublicSiteController
{
    public const CACHE_SECONDS = 120;

    private const TYPES = ['html' => 'text/html; charset=UTF-8', 'css' => 'text/css; charset=UTF-8', 'js' => 'text/javascript; charset=UTF-8', 'txt' => 'text/plain; charset=UTF-8', 'xml' => 'application/xml; charset=UTF-8', 'ics' => 'text/calendar; charset=UTF-8'];

    /** Il sito vive accanto all'area soci: niente script, niente moduli, niente cornici, solo risorse sue. Gli script compaiono solo se l'ente ha collegato un servizio (ConsentBundle). */
    private const SECURITY = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy' => "default-src 'self'; script-src 'none'; style-src 'self'; img-src 'self' data:; font-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
    ];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private SiteEditor $editor,
        private SiteModeration $moderation,
        private AddOns $addOns,
        private SiteAssets $assets,
        private SiteStats $stats,
        private SiteServices $services,
        private SiteModules $modules,
        private PublicLife $publicLife,
    ) {}

    public function show(string $site, ?string $path = null): Response
    {
        $row = $this->db->connection('pgsql')->table('core.published_sites as p')->join('core.orgs as o', 'o.id', '=', 'p.org_id')
            ->where('p.subdomain', $site)->where('o.status', 'active')->whereNull('o.deleted_at')->first(['p.site_id', 'p.org_id', 'o.name']);

        return $this->respond($row, $site, self::baseUrl($site), $path);
    }

    /** Il sito sull'indirizzo proprio dell'associazione: vale solo se l'indirizzo è verificato (stato «active») e di quell'associazione. */
    public function showOnDomain(string $host, ?string $path = null): Response
    {
        $host = strtolower($host);
        $row = $this->db->connection('pgsql')->table('core.published_sites as p')->join('core.orgs as o', 'o.id', '=', 'p.org_id')
            ->join('core.org_domains as d', 'd.org_id', '=', 'p.org_id')->where('p.custom_domain', $host)->where('d.domain', $host)->where('d.state', 'active')
            ->where('o.status', 'active')->whereNull('o.deleted_at')->first(['p.site_id', 'p.org_id', 'o.name', 'p.subdomain']);

        $sub = $row !== null && is_string($row->subdomain ?? null) ? $row->subdomain : '';

        return $this->respond($row, $sub, 'https://'.$host, $path);
    }

    private function respond(?object $row, string $site, string $baseUrl, ?string $path): Response
    {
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
        if (! $this->addOns->enabled(Feature::Site, $orgId)) {
            abort(404);
        }
        if ($path !== null && preg_match('#^media/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.webp$#', $path, $m) === 1) {
            return $this->media($siteId, $orgId, $m[1]);
        }
        if ($path !== null && preg_match('#^documenti/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/file$#', $path, $m) === 1) {
            return $this->document($siteId, $orgId, $m[1]);
        }
        $consent = $this->context->run($orgId, fn (): ConsentBundle => $this->consent($siteId, $orgId));
        $files = $this->context->run($orgId, fn (): ?array => $this->files($siteId, $orgId, $orgName, $baseUrl, $site, $consent));
        $key = $this->key($path);
        if ($files === null || ! isset($files[$key])) {
            abort(404);
        }
        $counts = ! $consent->ownStats || $consent->allows(request()->cookies->get('consenso_sito'), ServiceCategory::Statistics);
        if ($counts && request()->isMethod('GET') && ($key === 'index.html' || str_ends_with($key, '/index.html'))) {
            $page = $key === 'index.html' ? '/' : '/'.substr($key, 0, -10);
            $agent = request()->userAgent();
            $this->context->run($orgId, fn () => $this->stats->record($siteId, $page, $agent));
        }
        $ext = pathinfo($key, PATHINFO_EXTENSION);
        $security = self::SECURITY;
        $security['Content-Security-Policy'] = $consent->contentSecurityPolicy($security['Content-Security-Policy']);

        return new Response($files[$key], 200, [
            'Content-Type' => self::TYPES[$ext] ?? 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age='.self::CACHE_SECONDS,
            ...$security,
        ]);
    }

    /** Un'immagine del sito in linea: letta e decifrata qui, con cache lunga (l'identificativo non cambia mai contenuto). */
    private function media(string $siteId, string $orgId, string $assetId): Response
    {
        $found = $this->context->run($orgId, fn (): ?array => $this->loadMedia($siteId, $assetId));
        if ($found === null) {
            abort(404);
        }

        return new Response($found['bytes'], 200, ['Content-Type' => $found['mime'], 'Cache-Control' => 'public, max-age=86400', ...self::SECURITY]);
    }

    /** Un documento pubblico: si controlla a ogni richiesta, così tolto dal pubblico non si scarica più. */
    private function document(string $siteId, string $orgId, string $documentId): Response
    {
        $found = $this->context->run($orgId, fn (): ?array => Site::query()->find($siteId)?->status === 'published' ? $this->publicLife->documentFile($documentId) : null);
        if ($found === null) {
            abort(404);
        }

        return new Response($found['bytes'], 200, [
            'Content-Type' => $found['mime'], 'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $found['name'], str_replace(['%', '/', '\\'], '-', (string) preg_replace('/[^\x20-\x7E]/', '-', $found['name']))),
            'Cache-Control' => 'no-store', ...self::SECURITY,
        ]);
    }

    /** @return array{bytes: string, mime: string}|null */
    private function loadMedia(string $siteId, string $assetId): ?array
    {
        $site = Site::query()->find($siteId);
        $asset = $site !== null && $site->status === 'published' ? $this->assets->find($site, $assetId) : null;
        $bytes = $asset !== null ? $this->assets->bytes($asset) : null;

        return $asset !== null && $bytes !== null ? ['bytes' => $bytes, 'mime' => $asset->mime] : null;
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

    /** I servizi del catalogo e i moduli script approvati: senza, il sito resta senza script. */
    private function consent(string $siteId, string $orgId): ConsentBundle
    {
        $site = Site::query()->find($siteId);

        return $site === null ? new ConsentBundle : new ConsentBundle($this->services->active($site), $site->stats_enabled && $site->stats_consent, $this->modules->active($orgId, $siteId));
    }

    /** I collegamenti al modulo per i non soci, solo per le attività che lo accettano (e solo se Attività lo offre). */
    private function withBooking(SiteContent $content, string $sub): SiteContent
    {
        if (! app()->bound(PublicRequests::class)) {
            return $content;
        }
        $requests = app(PublicRequests::class);
        $appUrl = config('app.url');
        $booking = [];
        foreach ([...$content->events, ...$content->courses] as $activity) {
            if ($requests->open($activity->id)['open']) {
                $booking[$activity->id] = rtrim(is_string($appUrl) ? $appUrl : '', '/').'/prenota/'.$sub.'/'.$activity->id;
            }
        }

        return new SiteContent($content->events, $content->courses, $content->memberAreaUrl, $content->documents, $content->conventions, $booking);
    }

    /** @return array<string, string>|null null se il sito non è in linea */
    private function files(string $siteId, string $orgId, string $orgName, string $baseUrl, string $sub, ConsentBundle $consent): ?array
    {
        $site = Site::query()->find($siteId);
        if ($site === null || $site->status !== 'published' || $site->published_version_id === null) {
            return null;
        }
        $versionId = $site->published_version_id;
        $stats = $site->stats_enabled;

        /** @var array<string, string> */
        return Cache::remember('site-files:'.$versionId.':'.hash('sha256', $baseUrl).($stats ? ':s' : '').':'.hash('sha256', (string) json_encode($consent->files())), self::CACHE_SECONDS, function () use ($versionId, $orgId, $orgName, $baseUrl, $sub, $stats, $consent): array {
            $version = SiteVersion::query()->findOrFail($versionId);

            $appUrl = config('app.url');
            $report = rtrim(is_string($appUrl) ? $appUrl : '', '/').'/segnala/'.$sub;

            return (new SiteGenerator(null, $baseUrl, $report, $stats, $consent))->generate($version->spec, $this->editor->identity($orgName), $this->withBooking($this->editor->content($orgId), $sub));
        });
    }
}
