<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Portale\Entitlements\DomainDns;
use App\Modules\Portale\PortalConfig;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Controlla i domini personalizzati in attesa o in errore. Il cliente delega il dominio ai nostri nameserver (oppure,
 * se il collegamento con CNAME è acceso, punta un sottodominio come www al nostro nome con un record CNAME); poi il
 * dominio si associa al sottodominio dell'associazione in cPanel e AutoSSL emette il certificato. Qui si vede dall'esterno:
 * collegamento non ancora visibile → in attesa (errore dopo le ore di tolleranza); collegamento ok ma senza certificato →
 * in attesa del certificato; collegamento ok e HTTPS valido → attivo.
 */
final class VerifyDomainsCommand extends Command
{
    protected $signature = 'saas:portal:verify-domains';

    protected $description = 'Controlla delega DNS e certificato dei domini personalizzati in attesa';

    public function handle(DatabaseManager $db, DomainDns $dns, PortalConfig $config): int
    {
        $expected = $config->nameservers();
        $target = $config->cnameTarget();
        $rows = $db->connection('pgsql')->table('core.org_domains')->whereIn('state', ['pending', 'error', 'active'])->get(['org_id', 'domain', 'state', 'requested_at']);
        $active = 0;
        foreach ($rows as $row) {
            if (! is_string($row->org_id) || ! is_string($row->domain)) {
                continue;
            }
            $cname = $target !== null && self::subdomain($row->domain);
            $linked = ($expected !== [] && array_diff($expected, $dns->nameservers($row->domain)) === [])
                || ($cname && $dns->cname($row->domain) === $target);
            $hours = $config->delegationHours();
            $late = is_string($row->requested_at) && CarbonImmutable::parse($row->requested_at)->addHours($hours)->isPast();

            if ($linked && $dns->hasCertificate($row->domain)) {
                [$state, $message] = ['active', null];
                $active++;
            } elseif ($row->state === 'active') {
                // Era attivo ma non punta più a noi (scaduto, passato ad altri, certificato perso): l'area soci su questo dominio si ferma.
                [$state, $message] = ['pending', 'L\'indirizzo personalizzato non risulta più collegato: finché non torna a posto, l\'area soci non si apre da questo indirizzo. Controlla i record DNS indicati.'];
            } elseif ($linked) {
                [$state, $message] = ['pending', 'Collegamento corretto: il certificato HTTPS è in preparazione.'];
            } else {
                $list = implode(', ', $expected);
                $how = $cname ? "i nameserver {$list} oppure un record CNAME verso {$target}" : "i nameserver {$list}";
                [$state, $message] = [$late ? 'error' : 'pending', "Imposta per l'indirizzo {$row->domain} {$how}."];
            }
            $db->connection('pgsql')->table('core.org_domains')->where('org_id', $row->org_id)->update(['state' => $state, 'message' => $message, 'checked_at' => now()]);
        }
        $this->info("Domini controllati: {$rows->count()}, attivi: {$active}.");

        return self::SUCCESS;
    }

    /** Un CNAME vale solo per un sottodominio (www.esempio.it), mai per il dominio nudo. */
    public static function subdomain(string $domain): bool
    {
        return substr_count($domain, '.') >= 2;
    }
}
