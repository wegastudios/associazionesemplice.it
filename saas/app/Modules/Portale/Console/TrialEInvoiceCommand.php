<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Core\Contracts\OrgAccessChanged;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Su ordine del titolare (3/12/2026, «fai la prova fatture», sì al pacchetto «solo a prova-non-cliente»): il pacchetto
 * Fattura elettronica all'associazione di prova «PROVA – non cliente», e a nessun'altra, per la durata della prova del
 * ponte; con --togli si leva. Tocca solo diritti dati da saas:org:prova-area-soci o da questo comando (ref «prova»),
 * mai diritti del portale. Ogni concessione e ogni revoca vanno nel registro della piattaforma.
 */
#[AsCommand(name: 'saas:org:prova-fatture')]
final class TrialEInvoiceCommand extends Command
{
    /** Fatture comprese per l'anno: bastano per qualche prova. */
    public const YEARLY = 5;

    protected $signature = 'saas:org:prova-fatture {--togli : toglie il pacchetto invece di darlo}';

    protected $description = 'Dà (o toglie) il pacchetto Fattura elettronica all\'associazione di prova «PROVA – non cliente» (e a nessun\'altra)';

    public function handle(DatabaseManager $db): int
    {
        $pg = $db->connection('pgsql');
        $org = $pg->table('core.orgs')->where('slug', TrialMemberAreaCommand::SLUG)->whereNull('deleted_at')->first(['id', 'portal_ref']);
        if ($org === null || ! is_string($org->id)) {
            $this->error('L\'associazione di prova ('.TrialMemberAreaCommand::SLUG.') non c\'è.');

            return self::FAILURE;
        }
        if ($org->portal_ref !== null) {
            $this->error('L\'associazione di prova risulta legata al portale: non si tocca.');

            return self::FAILURE;
        }

        $current = $pg->table('core.org_entitlements')->where('org_id', $org->id)->first(['rev', 'claims']);
        $claims = $current !== null && is_string($current->claims) ? json_decode($current->claims, true) : null;
        if ($current !== null && (! is_array($claims) || ($claims['ref'] ?? null) !== TrialMemberAreaCommand::REF)) {
            $this->error('L\'associazione di prova ha già diritti che non vengono dai comandi di prova: non si tocca.');

            return self::FAILURE;
        }

        $remove = (bool) $this->option('togli');
        $packages = is_array($claims) && is_array($claims['packages'] ?? null) ? $claims['packages'] : [];
        $has = array_key_exists('einvoice', $packages);
        if ($remove === ! $has) {
            $this->info($remove ? 'L\'associazione di prova non ha Fattura elettronica: nulla da fare.' : 'L\'associazione di prova ha già Fattura elettronica: nulla da fare.');

            return self::SUCCESS;
        }
        if ($remove) {
            unset($packages['einvoice']);
        } else {
            $packages['einvoice'] = ['yearly' => self::YEARLY];
        }

        $rev = $current !== null && is_numeric($current->rev) ? (int) $current->rev + 1 : 1;
        $grant = is_array($claims) ? $claims : [
            'sub' => $org->id, 'ref' => TrialMemberAreaCommand::REF, 'status' => 'active', 'until' => '2099-12-31', 'trial_ends' => null,
            'members' => 0, 'operators' => 1, 'storage_gb' => 1, 'partner' => null,
        ];
        $grant['rev'] = $rev;
        $grant['packages'] = $packages === [] ? (object) [] : $packages;

        $pg->transaction(function () use ($pg, $org, $grant, $rev, $remove): void {
            $pg->table('core.org_entitlements')->upsert([[
                'org_id' => $org->id, 'rev' => $rev, 'status' => 'active', 'until' => '2099-12-31',
                'claims' => json_encode($grant, JSON_THROW_ON_ERROR), 'token' => TrialMemberAreaCommand::REF, 'received_at' => now(),
            ]], ['org_id'], ['rev', 'status', 'until', 'claims', 'token', 'received_at']);
            $pg->table('core.platform_audit')->insert([
                'id' => (string) Str::uuid7(),
                'staff_id' => null,
                'action' => $remove ? 'org.trial_package_removed' : 'org.trial_package_granted',
                'subject' => $org->id,
                'details' => json_encode(['package' => 'einvoice', 'slug' => TrialMemberAreaCommand::SLUG], JSON_THROW_ON_ERROR),
                'ip' => null,
                'created_at' => now(),
            ]);
        });
        event(new OrgAccessChanged((string) $org->id));

        $this->info($remove ? 'Fattura elettronica tolta all\'associazione di prova.' : 'Fattura elettronica data all\'associazione di prova.');

        return self::SUCCESS;
    }
}
