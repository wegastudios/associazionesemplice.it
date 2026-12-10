<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Piattaforma\Admin\SiteModerationNotice;
use App\Modules\Sito\Contracts\ModerationError;
use App\Modules\Sito\Contracts\SiteModeration;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/StaffHelpers.php';

/*
 * «Moderazione siti» in /saas/admin: siti e segnalazioni per tutto lo staff; sospendi e riattiva solo chi può modificare,
 * con il motivo obbligatorio, nel registro e con l'email al titolare. Il modulo Sito è sostituito da un finto che
 * ricorda le chiamate. Dati inventati.
 */

final class FakeSiteModeration implements SiteModeration
{
    /** @var list<array{0: string, 1: string, 2: string|null}> */
    public array $calls = [];

    public bool $suspended = false;

    public function __construct(private readonly string $orgId) {}

    public function sites(): array
    {
        return [['site_id' => '0190e5d4-0000-7000-8000-0000000000a1', 'org_id' => $this->orgId, 'org_name' => 'Polisportiva Alfa', 'subdomain' => 'alfa',
            'url' => 'https://alfa.example.test', 'published_at' => '2027-01-10T10:00:00+00:00', 'suspended' => $this->suspended,
            'suspended_at' => $this->suspended ? '2027-01-12T10:00:00+00:00' : null, 'reason' => $this->suspended ? 'Foto protetta' : null, 'reports' => 1]];
    }

    public function reports(): array
    {
        return [['id' => '0190e5d4-0000-7000-8000-0000000000b1', 'org_id' => $this->orgId, 'site_id' => '0190e5d4-0000-7000-8000-0000000000a1',
            'url' => 'https://alfa.example.test/galleria', 'title' => 'Galleria', 'note' => 'Foto di un fotografo senza permesso', 'reported_at' => '2027-01-11T10:00:00+00:00']];
    }

    public function suspend(string $orgId, ?string $siteId, string $reason): void
    {
        if ($this->suspended) {
            throw new ModerationError('Il sito è già sospeso.');
        }
        $this->calls[] = ['suspend', $orgId, $siteId];
        $this->suspended = true;
    }

    public function resume(string $orgId, ?string $siteId): void
    {
        $this->calls[] = ['resume', $orgId, $siteId];
        $this->suspended = false;
    }

    /** @var list<string> */
    public array $handled = [];

    public function markHandled(string $reportId): void
    {
        if (in_array($reportId, $this->handled, true)) {
            throw new ModerationError('Già gestita.');
        }
        $this->handled[] = $reportId;
    }

    public function isSuspended(string $orgId, ?string $siteId = null): bool
    {
        return $this->suspended;
    }
}

beforeEach(function (): void {
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $this->fake = new FakeSiteModeration($this->org->id);
    $this->app->instance(SiteModeration::class, $this->fake);
    $this->site = '0190e5d4-0000-7000-8000-0000000000a1';
});

it('mostra siti e segnalazioni; chi è in sola lettura non vede le azioni e non può agire', function (): void {
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));

    $this->get('/saas/admin/moderazione-siti')->assertOk()
        ->assertSee('Moderazione siti')->assertSee('alfa')->assertSee('Foto di un fotografo senza permesso')->assertSee('Online')
        ->assertDontSee('Sospendi</button>', false);
    $this->post('/saas/admin/moderazione-siti/'.$this->org->id.'/'.$this->site.'/sospendi', ['reason' => 'Copyright'])->assertForbidden();
    expect($this->fake->calls)->toBe([]);
});

it('sospende e riattiva con il motivo obbligatorio, nel registro e con l\'email al titolare', function (): void {
    $staff = makeStaff();
    loginStaff($this, $staff);
    $base = '/saas/admin/moderazione-siti/'.$this->org->id.'/'.$this->site;

    $this->post($base.'/sospendi', ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->post('/saas/admin/moderazione-siti/'.$this->org->id.'/0190e5d4-0000-7000-8000-0000000000ff/sospendi', ['reason' => 'Copyright'])->assertNotFound();
    expect($this->fake->calls)->toBe([]);

    $this->post($base.'/sospendi', ['reason' => 'Foto protetta da copyright'])->assertRedirect('/saas/admin/moderazione-siti')
        ->assertSessionHas('status', 'Sito sospeso. Il titolare riceve un\'email con il motivo.');
    expect($this->fake->calls)->toBe([['suspend', $this->org->id, $this->site]])
        ->and(DB::table('core.platform_audit')->where('action', 'site.suspended')->where('staff_id', $staff->id)->where('subject', $this->org->id)
            ->where('details->reason', 'Foto protetta da copyright')->exists())->toBeTrue();
    Notification::assertSentTo(new AnonymousNotifiable, SiteModerationNotice::class,
        fn (SiteModerationNotice $n, array $channels, AnonymousNotifiable $to): bool => $n->suspended && $to->routes['mail'] === 'titolare@example.com' && $n->reason === 'Foto protetta da copyright');

    $this->post($base.'/sospendi', ['reason' => 'Di nuovo'])->assertSessionHasErrors('reason');
    $this->get('/saas/admin/moderazione-siti')->assertSee('Sospeso dal')->assertSee('Riattiva')->assertSee('class="primary"', false);

    $this->post($base.'/riattiva', ['reason' => 'Foto tolta'])->assertRedirect('/saas/admin/moderazione-siti');
    expect($this->fake->calls[1])->toBe(['resume', $this->org->id, $this->site])
        ->and(DB::table('core.platform_audit')->where('action', 'site.resumed')->exists())->toBeTrue();
});

it('segna gestita una segnalazione con il motivo, nel registro; la sola lettura non può', function (): void {
    $report = '0190e5d4-0000-7000-8000-0000000000b1';
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));
    $this->get('/saas/admin/moderazione-siti')->assertDontSee('Segna gestita');
    $this->post('/saas/admin/moderazione-siti/segnalazioni/'.$report.'/gestita', ['reason' => 'Fatto'])->assertForbidden();
    expect($this->fake->handled)->toBe([]);

    $staff = makeStaff();
    loginStaff($this, $staff);
    $this->get('/saas/admin/moderazione-siti')->assertSee('Segna gestita');
    $this->post('/saas/admin/moderazione-siti/segnalazioni/'.$report.'/gestita', ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->post('/saas/admin/moderazione-siti/segnalazioni/0190e5d4-0000-7000-8000-0000000000ff/gestita', ['reason' => 'Fatto'])->assertNotFound();
    expect($this->fake->handled)->toBe([]);

    $this->post('/saas/admin/moderazione-siti/segnalazioni/'.$report.'/gestita', ['reason' => 'Foto tolta dal fotografo'])
        ->assertRedirect('/saas/admin/moderazione-siti')->assertSessionHas('status', 'Segnalazione segnata come gestita.');
    expect($this->fake->handled)->toBe([$report])
        ->and(DB::table('core.platform_audit')->where('action', 'site.report.handled')->where('staff_id', $staff->id)->where('subject', $this->org->id)
            ->where('details->reason', 'Foto tolta dal fotografo')->where('details->report', $report)->exists())->toBeTrue();
});
