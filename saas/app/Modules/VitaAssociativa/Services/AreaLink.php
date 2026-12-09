<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Database\DatabaseManager;

/** L'indirizzo dell'area soci dell'associazione, per le email (vuoto se non ha il pacchetto «area soci»). */
final readonly class AreaLink
{
    public function __construct(private OrgContext $context, private DatabaseManager $db, private Entitlements $entitlements) {}

    /** @return string|null l'indirizzo della pagina indicata (per esempio «vita»), o null senza area soci */
    public function url(string $page = ''): ?string
    {
        $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->first(['id', 'slug']);
        if ($org === null || ! is_string($org->id ?? null) || ! is_string($org->slug ?? null) || $org->slug === '' || ! $this->entitlements->for($org->id)->has(Package::MemberArea)) {
            return null;
        }
        $custom = $this->db->connection('pgsql')->table('core.org_domains')->where('org_id', $org->id)->where('state', 'active')->value('domain');
        $app = config('app.url');
        $scheme = is_string($app) ? parse_url($app, PHP_URL_SCHEME) : null;
        $members = config('saas.members_domain');
        $host = is_string($custom) && $custom !== '' ? $custom : $org->slug.'.'.(is_string($members) ? $members : 'associazionesemplice.it');

        return (is_string($scheme) ? $scheme : 'https').'://'.$host.'/area'.($page === '' ? '' : '/'.$page);
    }
}
