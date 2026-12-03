<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Notifications\AddOnDataNotice;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Dati degli add-on tolti (decisione del titolare del 2/12/2026). Ogni notte, per le associazioni con abbonamento:
 *  - pacchetto tolto e dati ancora presenti → si segna il giorno (i dati restano, ma pagine ed esportazione non li danno più);
 *  - pacchetto tornato → la riga si toglie e tutto riappare com'era;
 *  - a 30 e a 7 giorni dalla cancellazione → email al titolare;
 *  - a 12 mesi → si cancellano (AddOnData::purge di ogni modulo del pacchetto) e resta nel registro.
 * Avvisi e cancellazione solo con `saas.addons.purge_enabled` acceso: spento, si segnano soltanto i giorni.
 * Le associazioni senza abbonamento (create a mano) non si toccano: decidono gli interruttori.
 */
final readonly class AddOnRetirements
{
    public const KEEP_MONTHS = 12;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Entitlements $entitlements,
        private AuditLog $audit,
        private Container $app,
    ) {}

    /** @return array{marked: int, restored: int, notified: int, purged: int} */
    public function run(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $enabled = config('saas.addons.purge_enabled') === true;
        $sources = $this->sources();
        $out = ['marked' => 0, 'restored' => 0, 'notified' => 0, 'purged' => 0];
        if ($sources === []) {
            return $out;
        }

        $orgs = $this->central()->table('core.org_entitlements as e')->join('core.orgs as o', 'o.id', '=', 'e.org_id')
            ->whereNull('o.deleted_at')->where('e.rev', '>', 0)->pluck('e.org_id')->all();
        foreach ($orgs as $orgId) {
            if (! is_string($orgId)) {
                continue;
            }
            try {
                $this->org($orgId, $sources, $today, $enabled, $out);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** Il giorno in cui i dati del pacchetto si cancellano: 12 mesi dopo l'ultimo giorno in cui l'add-on lavorava. */
    public static function purgeOn(string $stoppedOn): CarbonImmutable
    {
        return CarbonImmutable::parse($stoppedOn)->addMonthsNoOverflow(self::KEEP_MONTHS);
    }

    /**
     * @param  array<string, list<AddOnData>>  $sources
     * @param  array{marked: int, restored: int, notified: int, purged: int}  $out
     */
    private function org(string $orgId, array $sources, CarbonImmutable $today, bool $enabled, array &$out): void
    {
        $rights = $this->entitlements->for($orgId);
        $table = fn () => $this->central()->table('core.addon_retirements')->where('org_id', $orgId);
        foreach ($sources as $package => $modules) {
            $row = $table()->where('package', $package)->first();
            if (array_key_exists($package, $rights->packages)) {
                if ($row !== null && ($row->purged_at ?? null) === null) {
                    $table()->where('package', $package)->delete();
                    $this->context->run($orgId, fn () => $this->audit->record('addon.restored', null, null, ['package' => $package]));
                    $out['restored']++;
                }

                continue;
            }
            if ($row === null) {
                $rows = $this->context->run($orgId, fn (): int => array_sum(array_map(static fn (AddOnData $d): int => $d->count(), $modules)));
                if ($rows > 0) {
                    $this->central()->table('core.addon_retirements')->insert(['org_id' => $orgId, 'package' => $package, 'stopped_on' => $today->toDateString()]);
                    $this->context->run($orgId, fn () => $this->audit->record('addon.retired', null, null, ['package' => $package, 'rows' => $rows]));
                    $out['marked']++;
                }

                continue;
            }
            if (! $enabled || ($row->purged_at ?? null) !== null || ! is_string($row->stopped_on ?? null)) {
                continue;
            }
            $purgeOn = self::purgeOn($row->stopped_on);
            if ($today->gte($purgeOn)) {
                $removed = $this->context->run($orgId, fn (): int => array_sum(array_map(static fn (AddOnData $d): int => $d->purge(), $modules)));
                $table()->where('package', $package)->update(['purged_at' => now()]);
                $this->context->run($orgId, fn () => $this->audit->record('addon.data_purged', null, null, ['package' => $package, 'rows' => $removed]));
                $out['purged']++;
            } elseif ($today->gte($purgeOn->subDays(7)) && ($row->notified_7 ?? null) === null) {
                $this->notify($orgId, $package, $purgeOn);
                $table()->where('package', $package)->update(['notified_7' => now(), 'notified_30' => $row->notified_30 ?? now()]);
                $out['notified']++;
            } elseif ($today->gte($purgeOn->subDays(30)) && ($row->notified_30 ?? null) === null) {
                $this->notify($orgId, $package, $purgeOn);
                $table()->where('package', $package)->update(['notified_30' => now()]);
                $out['notified']++;
            }
        }
    }

    private function notify(string $orgId, string $package, CarbonImmutable $purgeOn): void
    {
        $owner = $this->central()->table('core.org_users as m')->join('core.users as u', 'u.id', '=', 'm.user_id')
            ->where('m.org_id', $orgId)->where('m.role', OrgRole::Owner->value)->orderBy('m.created_at')->first(['u.email', 'u.name']);
        $org = $this->central()->table('core.orgs')->where('id', $orgId)->value('name');
        $email = $owner === null ? null : ($owner->email ?? null);
        $name = $owner === null ? null : ($owner->name ?? null);
        if (! is_string($email) || ! is_string($org)) {
            return;
        }
        Notification::route('mail', $email)->notify(new AddOnDataNotice(is_string($name) ? $name : '', $org, $package, $purgeOn->format('d/m/Y')));
        $this->context->run($orgId, fn () => $this->audit->record('addon.purge_notice', null, null, ['package' => $package, 'purge_on' => $purgeOn->toDateString()]));
    }

    /** @return array<string, list<AddOnData>> per pacchetto, i moduli che ne tengono i dati */
    private function sources(): array
    {
        $out = [];
        foreach ($this->app->tagged(AddOnData::TAG) as $data) {
            if ($data instanceof AddOnData && ($package = $data->feature()->package()) !== null) {
                $out[$package->value][] = $data;
            }
        }

        return $out;
    }

    private function central(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
