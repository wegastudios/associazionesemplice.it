<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Entitlements\AddOnRetirements;
use App\Modules\Portale\Entitlements\EntitlementReader;
use App\Modules\Portale\Notifications\AddOnDataNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Add-on tolti (decisione del titolare del 2/12/2026): si segna il giorno, i dati restano 12 mesi, avvisi a 30 e 7
 * giorni, poi la cancellazione; se l'add-on torna prima, tutto riappare. Avvisi e cancellazione solo con l'interruttore.
 * Un modulo finto con il pacchetto «site» tiene il conto. Dati inventati.
 */

final class FakeSiteData implements AddOnData
{
    public static int $rows = 3;

    public static int $purged = 0;

    public function feature(): Feature
    {
        return Feature::Site;
    }

    public function count(): int
    {
        return self::$rows;
    }

    public function purge(): int
    {
        self::$purged++;
        $n = self::$rows;
        self::$rows = 0;

        return $n;
    }
}

/** @param  list<string>  $packages */
function retirementRights(string $orgId, array $packages): void
{
    $claims = ['sub' => $orgId, 'ref' => 'sub_prova', 'rev' => 1, 'status' => 'active', 'until' => '2099-12-31', 'trial_ends' => null,
        'members' => 10, 'operators' => 3, 'storage_gb' => 1, 'partner' => null, 'packages' => (object) array_fill_keys($packages, [])];
    DB::table('core.org_entitlements')->upsert([['org_id' => $orgId, 'rev' => 1, 'status' => 'active', 'until' => '2099-12-31',
        'claims' => json_encode($claims, JSON_THROW_ON_ERROR), 'token' => 'prova', 'received_at' => now()]],
        ['org_id'], ['rev', 'status', 'until', 'claims', 'token', 'received_at']);
    app(EntitlementReader::class)->forget($orgId);
    app()->forgetScopedInstances();
}

beforeEach(function (): void {
    Notification::fake();
    FakeSiteData::$rows = 3;
    FakeSiteData::$purged = 0;
    app()->tag([FakeSiteData::class], AddOnData::TAG);
    $this->org = $this->createOrg('Pro loco Beta');
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
});

it('segna l\'add-on tolto, lo dimentica se torna, e senza interruttore non avvisa né cancella', function (): void {
    config(['saas.addons.purge_enabled' => false]);
    retirementRights($this->org->id, ['site']);
    expect(app(AddOnRetirements::class)->run()['marked'])->toBe(0);

    retirementRights($this->org->id, []);
    expect(app(AddOnRetirements::class)->run()['marked'])->toBe(1)
        ->and(DB::table('core.addon_retirements')->where('org_id', $this->org->id)->value('package'))->toBe('site');

    // Un anno dopo, con l'interruttore spento: niente avvisi, niente cancellazione.
    $r = app(AddOnRetirements::class)->run(CarbonImmutable::today()->addYears(2));
    expect($r['notified'] + $r['purged'])->toBe(0)->and(FakeSiteData::$purged)->toBe(0);

    // Torna l'add-on: la riga si toglie.
    retirementRights($this->org->id, ['site']);
    expect(app(AddOnRetirements::class)->run()['restored'])->toBe(1)
        ->and(DB::table('core.addon_retirements')->where('org_id', $this->org->id)->exists())->toBeFalse();
});

it('con l\'interruttore acceso avvisa a 30 e a 7 giorni e cancella dopo 12 mesi, una volta sola', function (): void {
    config(['saas.addons.purge_enabled' => true]);
    retirementRights($this->org->id, []);
    $today = CarbonImmutable::today();
    app(AddOnRetirements::class)->run($today);
    $purgeOn = AddOnRetirements::purgeOn($today->toDateString());

    expect(app(AddOnRetirements::class)->run($purgeOn->subDays(40))['notified'])->toBe(0)
        ->and(app(AddOnRetirements::class)->run($purgeOn->subDays(30))['notified'])->toBe(1)
        ->and(app(AddOnRetirements::class)->run($purgeOn->subDays(20))['notified'])->toBe(0)
        ->and(app(AddOnRetirements::class)->run($purgeOn->subDays(7))['notified'])->toBe(1);
    Notification::assertSentOnDemandTimes(AddOnDataNotice::class, 2);

    expect(app(AddOnRetirements::class)->run($purgeOn)['purged'])->toBe(1)
        ->and(FakeSiteData::$purged)->toBe(1)
        ->and(app(AddOnRetirements::class)->run($purgeOn->addDay())['purged'])->toBe(0)
        ->and(DB::table('core.addon_retirements')->where('org_id', $this->org->id)->value('purged_at'))->not->toBeNull();
});

it('non tocca le associazioni senza abbonamento dal portale', function (): void {
    config(['saas.addons.purge_enabled' => true]);
    expect(app(AddOnRetirements::class)->run()['marked'])->toBe(0);
});

it('per la Fattura elettronica l\'avviso chiede di scaricare l\'esportazione completa per la conservazione di legge', function (): void {
    $mail = (new App\Modules\Portale\Notifications\AddOnDataNotice('Anna', 'Polisportiva Alfa', 'einvoice', '04/12/2027'))->toMail(new stdClass);
    $text = implode("\n", $mail->introLines);

    expect($mail->subject)->toBe('Associazione Semplice · I dati della fattura elettronica si cancellano il 04/12/2027')
        ->and($mail->greeting)->toBe('Ciao Anna,')
        ->and($text)->toContain('Polisportiva Alfa non ha più l\'add-on Fattura elettronica.')
        ->and($text)->toContain('a carico dell\'associazione')
        ->and($text)->toContain('Gestionale → Esportazione completa')
        ->and($text)->toContain('Archivio di legge');

    $other = (new App\Modules\Portale\Notifications\AddOnDataNotice('', 'Polisportiva Alfa', 'site', '04/12/2027'))->toMail(new stdClass);
    expect($other->subject)->toBe('Associazione Semplice · I dati di «Sito» si cancellano il 04/12/2027')
        ->and($other->greeting)->toBe('Ciao,');
});
