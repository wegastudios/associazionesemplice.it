<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Core\Contracts\OrgAccessChanged;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Su ordine del titolare (1/12/2026): il pacchetto Area soci all'associazione di prova «PROVA – non cliente», e a
 * nessun'altra. Sottodominio e pacchetto sono fissi, senza argomenti. L'associazione non viene dal portale (niente
 * portal_ref): i diritti sono quelli di base (un operatore, nessun tetto di soci) più Area soci, senza scadenza.
 * Se ha già diritti che non sono questi (per esempio dal portale) non tocca nulla. Ogni concessione va nel registro
 * della piattaforma.
 */
#[AsCommand(name: 'saas:org:prova-area-soci')]
final class TrialMemberAreaCommand extends Command
{
    public const SLUG = 'prova-non-cliente';

    public const REF = 'prova';

    protected $signature = 'saas:org:prova-area-soci';

    protected $description = 'Dà il pacchetto Area soci all\'associazione di prova «PROVA – non cliente» (e a nessun\'altra)';

    public function handle(DatabaseManager $db): int
    {
        $pg = $db->connection('pgsql');
        $org = $pg->table('core.orgs')->where('slug', self::SLUG)->whereNull('deleted_at')->first(['id', 'portal_ref']);
        if ($org === null || ! is_string($org->id)) {
            $this->error('L\'associazione di prova ('.self::SLUG.') non c\'è.');

            return self::FAILURE;
        }
        if ($org->portal_ref !== null) {
            $this->error('L\'associazione di prova risulta legata al portale: non si tocca.');

            return self::FAILURE;
        }

        $current = $pg->table('core.org_entitlements')->where('org_id', $org->id)->value('claims');
        $claims = is_string($current) ? json_decode($current, true) : null;
        if ($current !== null && (! is_array($claims) || ($claims['ref'] ?? null) !== self::REF)) {
            $this->error('L\'associazione di prova ha già diritti che non vengono da questo comando: non si tocca.');

            return self::FAILURE;
        }
        if (is_array($claims) && is_array($claims['packages'] ?? null) && array_key_exists('member_area', $claims['packages'])) {
            $this->info('L\'associazione di prova ha già Area soci: nulla da fare.');

            return self::SUCCESS;
        }

        $grant = [
            'sub' => $org->id, 'ref' => self::REF, 'rev' => 1, 'status' => 'active', 'until' => '2099-12-31', 'trial_ends' => null,
            'members' => 0, 'operators' => 1, 'storage_gb' => 1, 'partner' => null,
            'packages' => ['member_area' => []],
        ];
        $pg->transaction(function () use ($pg, $org, $grant): void {
            $pg->table('core.org_entitlements')->upsert([[
                'org_id' => $org->id, 'rev' => 1, 'status' => 'active', 'until' => '2099-12-31',
                'claims' => json_encode($grant, JSON_THROW_ON_ERROR), 'token' => self::REF, 'received_at' => now(),
            ]], ['org_id'], ['rev', 'status', 'until', 'claims', 'token', 'received_at']);
            $pg->table('core.platform_audit')->insert([
                'id' => (string) Str::uuid7(),
                'staff_id' => null,
                'action' => 'org.trial_package_granted',
                'subject' => $org->id,
                'details' => json_encode(['package' => 'member_area', 'slug' => self::SLUG], JSON_THROW_ON_ERROR),
                'ip' => null,
                'created_at' => now(),
            ]);
        });
        event(new OrgAccessChanged((string) $org->id));

        $this->info('Area soci data all\'associazione di prova.');

        return self::SUCCESS;
    }
}
