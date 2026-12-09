<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\SiteHosts;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Riconosce le richieste per un sito pubblicato: GET sul sottodominio di un sito in linea, su un percorso non riservato. */
final readonly class PublishedSiteHosts implements SiteHosts
{
    public function __construct(private DatabaseManager $db) {}

    public function serves(Request $request): bool
    {
        $label = self::label($request->getHost());

        return $label !== null && $this->eligible($request)
            && Cache::remember(self::key($label), 60, fn (): bool => $this->db->connection('pgsql')->table('core.published_sites')->where('subdomain', $label)->exists());
    }

    /** Un sito pubblicato sull'indirizzo proprio verificato dell'associazione (GET, percorso non riservato). */
    public function servesDomain(Request $request): bool
    {
        $host = strtolower($request->getHost());
        if (self::label($host) !== null || ! $this->eligible($request)) {
            return false;
        }

        return Cache::remember(self::domainKey($host), 60, fn (): bool => $this->db->connection('pgsql')->table('core.published_sites as p')
            ->join('core.org_domains as d', 'd.org_id', '=', 'p.org_id')->where('p.custom_domain', $host)->where('d.domain', $host)->where('d.state', 'active')->exists());
    }

    private function eligible(Request $request): bool
    {
        return in_array($request->getMethod(), ['GET', 'HEAD'], true) && ! ReservedPaths::isReserved($request->path() === '/' ? '' : $request->path());
    }

    public static function key(string $subdomain): string
    {
        return 'site-host:'.$subdomain;
    }

    public static function domainKey(string $domain): string
    {
        return 'site-domain:'.strtolower($domain);
    }

    /** «nome» di nome.<dominio dei soci>, se il host è fatto così. */
    private static function label(string $host): ?string
    {
        $domain = config('saas.members_domain');
        $domain = is_string($domain) && $domain !== '' ? $domain : 'associazionesemplice.it';
        $host = strtolower($host);
        if (preg_match('/^([a-z0-9-]{3,63})\.'.preg_quote($domain, '/').'$/', $host, $m) !== 1) {
            return null;
        }

        return ReservedPaths::isReservedLabel($m[1]) ? null : $m[1];
    }
}
