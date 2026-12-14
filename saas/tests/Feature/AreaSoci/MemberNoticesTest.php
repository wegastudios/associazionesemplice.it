<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Avvisi nell'area soci: il referente scrive agli iscritti, chi li riceve li trova in bacheca.

beforeEach(function (): void {
    Mail::fake();
    Queue::fake();
    config(['saas.communications.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'communications' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Avvisi');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->coach, $this->pupil, $this->course] = $this->orgContext()->run($this->org->id, function (): array {
        app(OrgSettings::class)->set('ente.email', 'segreteria@example.org');
        app(OrgSettings::class)->set('ente.phone', '333 1234567');
        $coach = Person::create(['first_name' => 'Ada', 'last_name' => 'Neri', 'email' => 'ada@example.com']);
        $pupil = Person::create(['first_name' => 'Bruno', 'last_name' => 'Gialli', 'email' => 'bruno@example.com']);
        $course = (string) Str::uuid7();
        DB::table('app.activities')->insert(['org_id' => $this->org->id, 'id' => $course, 'name' => 'Yoga', 'kind' => 'course', 'social_year' => (string) now()->year, 'instructor_person_id' => $coach->id]);
        DB::table('app.enrollments')->insert(['org_id' => $this->org->id, 'id' => (string) Str::uuid7(), 'activity_id' => $course, 'person_id' => $pupil->id, 'start_month' => now()->format('Y-m')]);

        return [$coach, $pupil, $course];
    });
});

function ntcCookie(object $test, Person $person): string
{
    $link = (string) $test->actingAs($test->owner)->postJson("/gestionale/soci/{$person->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

it('il referente scrive agli iscritti, senza indirizzi né IBAN, e l\'iscritto lo trova in bacheca', function (): void {
    $coach = ntcCookie($this, $this->coach);
    $send = fn (string $body) => $this->withUnencryptedCookie('as_socio', $coach)->post($this->host.'/area/avvisi', ['activity_id' => $this->course, 'subject' => 'Cambio sala', 'body' => $body]);
    $send('Pagate qui: www.example.com')->assertSessionHasErrors('ledger');
    $send('Bonifico su IT60 X054 2811 1010 0000 0123 456')->assertSessionHasErrors('ledger');
    $send('Domani si va in sala grande.')->assertSessionHas('status', 'Avviso inviato a 1 persona.');

    $pupil = ntcCookie($this, $this->pupil);
    $this->withUnencryptedCookie('as_socio', $pupil)->get($this->host.'/area/avvisi')
        ->assertInertia(fn (Assert $p) => $p->component('AreaSoci/Avvisi')->where('notices.0.subject', 'Yoga: Cambio sala')->has('leading', 0));
    // Chi non è referente non scrive.
    $this->withUnencryptedCookie('as_socio', $pupil)->post($this->host.'/area/avvisi', ['activity_id' => $this->course, 'subject' => 'x', 'body' => 'y'])->assertSessionHasErrors('ledger');
});

it('con le comunicazioni spente la pagina non esiste', function (): void {
    $coach = ntcCookie($this, $this->coach);
    config(['saas.communications.enabled' => false]);
    $fake = app(Entitlements::class);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, $fake);
    $this->withUnencryptedCookie('as_socio', $coach)->get($this->host.'/area/avvisi')->assertNotFound();
});
