<?php

declare(strict_types=1);

use App\Modules\Contabilita\Refunds\RefundMail;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Interruttori per singola associazione (piano del 1/12/2026): l'impostazione dell'associazione vince sul valore globale,
 * in tutte e due le direzioni; le dipendenze valgono sempre; pagine, rotte, flag, lavori notturni e posta in coda seguono
 * l'associazione, senza fughe tra associazioni nello stesso processo. Dati inventati.
 */

function features(): Features
{
    return app(Features::class);
}

it('l\'impostazione dell\'associazione vince sul globale, in tutte e due le direzioni', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    $beta = $this->createOrg('Circolo Beta');

    config(['saas.funds.enabled' => false]);
    features()->set($alfa->id, Feature::Funds, FeatureSetting::On, null);
    expect(features()->enabled(Feature::Funds, $alfa->id))->toBeTrue()
        ->and(features()->enabled(Feature::Funds, $beta->id))->toBeFalse()
        // Fuori da ogni associazione vale il globale.
        ->and(features()->enabled(Feature::Funds))->toBeFalse();

    config(['saas.funds.enabled' => true]);
    features()->set($alfa->id, Feature::Funds, FeatureSetting::Off, null);
    expect(features()->enabled(Feature::Funds, $alfa->id))->toBeFalse()
        ->and(features()->enabled(Feature::Funds, $beta->id))->toBeTrue()
        ->and(features()->enabled(Feature::Funds))->toBeTrue();

    // «Segue il globale»: la riga si cancella.
    features()->set($alfa->id, Feature::Funds, null, null);
    expect(DB::table('core.org_features')->where('org_id', $alfa->id)->exists())->toBeFalse()
        ->and(features()->enabled(Feature::Funds, $alfa->id))->toBeTrue()
        ->and(features()->settings($alfa->id))->toBe([]);

    // Senza orgId vale l'associazione corrente.
    features()->set($beta->id, Feature::Funds, FeatureSetting::Off, null);
    $this->orgContext()->run($beta->id, fn () => expect(features()->enabled(Feature::Funds))->toBeFalse());
    $this->orgContext()->run($alfa->id, fn () => expect(features()->enabled(Feature::Funds))->toBeTrue());
});

it('le dipendenze valgono sempre: senza i fondi le spese ai fondi restano spente', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    config(['saas.funds.enabled' => false, 'saas.fund_watch.enabled' => true]);

    expect(features()->enabled(Feature::FundWatch, $alfa->id))->toBeFalse();
    features()->set($alfa->id, Feature::FundWatch, FeatureSetting::OnAnyPlan, null);
    expect(features()->enabled(Feature::FundWatch, $alfa->id))->toBeFalse()
        ->and(features()->ignoresPlan(Feature::FundWatch, $alfa->id))->toBeFalse();

    features()->set($alfa->id, Feature::Funds, FeatureSetting::On, null);
    expect(features()->enabled(Feature::FundWatch, $alfa->id))->toBeTrue()
        ->and(features()->ignoresPlan(Feature::FundWatch, $alfa->id))->toBeTrue();
});

it('due associazioni nella stessa istanza: pagine, rotte e flag dell\'interfaccia seguono ognuna la sua impostazione', function (): void {
    config(['saas.volunteer_refunds.enabled' => false]);
    $alfa = $this->createOrg('Polisportiva Alfa');
    $beta = $this->createOrg('Circolo Beta');
    $anna = $this->createUser('anna@example.com', twoFactor: true);
    $bruno = $this->createUser('bruno@example.com', twoFactor: true);
    $this->addOperator($alfa, $anna, OrgRole::Owner);
    $this->addOperator($beta, $bruno, OrgRole::Owner);
    features()->set($alfa->id, Feature::VolunteerRefunds, FeatureSetting::On, null);

    // Richieste di fila, nello stesso processo, alternando le associazioni: nessuna fuga.
    foreach ([1, 2] as $round) {
        $this->actingAs($anna)->get('/gestionale/rimborsi')->assertOk();
        $this->actingAs($bruno)->get('/gestionale/rimborsi')->assertNotFound();
        $this->actingAs($anna)->get('/gestionale/soci')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('org.volunteer_refunds', true)->where('org.features', fn ($f): bool => in_array('volunteer_refunds', collect($f)->all(), true)));
        $this->actingAs($bruno)->get('/gestionale/soci')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('org.volunteer_refunds', false)->where('org.features', fn ($f): bool => ! in_array('volunteer_refunds', collect($f)->all(), true)));
        app()->forgetScopedInstances();
    }

    // Il contrario: acceso per tutte, spento solo per Beta.
    config(['saas.volunteer_refunds.enabled' => true]);
    features()->set($alfa->id, Feature::VolunteerRefunds, null, null);
    features()->set($beta->id, Feature::VolunteerRefunds, FeatureSetting::Off, null);
    $this->actingAs($anna)->get('/gestionale/rimborsi')->assertOk();
    $this->actingAs($bruno)->get('/gestionale/rimborsi')->assertNotFound();
    $this->actingAs($bruno)->post('/gestionale/rimborsi', ['person_id' => '0190e5d4-0000-7000-8000-000000000000'])->assertNotFound();
});

it('il lavoro notturno lavora solo per le associazioni con la funzione accesa', function (): void {
    config(['saas.person_delete.enabled' => false]);
    $alfa = $this->createOrg('Polisportiva Alfa');
    $beta = $this->createOrg('Circolo Beta');
    $deleted = [];
    foreach ([$alfa, $beta] as $org) {
        $deleted[$org->id] = $this->orgContext()->run($org->id, function (): string {
            $p = Person::create(['first_name' => 'Carla', 'last_name' => 'Rossi', 'email' => 'carla@example.com']);
            $p->delete();

            return $p->id;
        });
    }
    features()->set($alfa->id, Feature::PersonDelete, FeatureSetting::On, null);

    $this->artisan('saas:people:purge')->assertSuccessful();

    $anonymized = fn (string $orgId): mixed => $this->orgContext()->run($orgId, fn (): mixed => DB::table('app.people')->where('id', $deleted[$orgId])->value('anonymized_at'));
    expect($anonymized($alfa->id))->not->toBeNull()
        ->and($anonymized($beta->id))->toBeNull();
});

it('un\'email in coda non parte se nel frattempo la funzione è stata spenta per la sua associazione', function (): void {
    Notification::fake();
    config(['saas.volunteer_refunds.enabled' => false]);
    $alfa = $this->createOrg('Polisportiva Alfa');
    features()->set($alfa->id, Feature::VolunteerRefunds, FeatureSetting::On, null);
    $mail = fn (): QueuedMail => QueuedMail::notification(Notification::route('mail', 'marco@example.com'), new RefundMail('Rimborso approvato', 'Ciao Marco,', 'Il rimborso è approvato.', 'Polisportiva Alfa', null),
        MailQueue::BULK, now()->addHour())->forFeature(Feature::VolunteerRefunds, $alfa->id);

    // Accesa quando il lavoro parte: si manda.
    $first = $mail();
    app()->forgetScopedInstances();
    $first->handle();
    Notification::assertSentOnDemandTimes(RefundMail::class, 1);

    // Messa in coda, poi la funzione si spegne: quando il lavoro parte non si manda.
    $second = $mail();
    features()->set($alfa->id, Feature::VolunteerRefunds, FeatureSetting::Off, null);
    app()->forgetScopedInstances();
    expect($second)->toBeInstanceOf(QueuedMail::class);
    $second->handle();
    Notification::assertSentOnDemandTimes(RefundMail::class, 1);
});

it('«accesa anche fuori piano» supera il controllo del piano solo per quell\'associazione', function (): void {
    config(['saas.credits.enabled' => true]);
    // Piano senza la moneta interna per tutte.
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null, null, 'piccola');
        }
    });
    $alfa = $this->createOrg('Polisportiva Alfa');
    $beta = $this->createOrg('Circolo Beta');
    features()->set($alfa->id, Feature::Credits, FeatureSetting::OnAnyPlan, null);
    features()->set($beta->id, Feature::Credits, FeatureSetting::On, null);

    expect($this->orgContext()->run($alfa->id, fn (): bool => app(CreditService::class)->enabled()))->toBeTrue()
        ->and($this->orgContext()->run($beta->id, fn (): bool => app(CreditService::class)->enabled()))->toBeFalse()
        ->and(features()->ignoresPlan(Feature::Credits, $alfa->id))->toBeTrue()
        ->and(features()->ignoresPlan(Feature::Credits, $beta->id))->toBeFalse();

    // Spenta per l'associazione: nemmeno «fuori piano».
    features()->set($alfa->id, Feature::Credits, FeatureSetting::Off, null);
    expect($this->orgContext()->run($alfa->id, fn (): bool => app(CreditService::class)->enabled()))->toBeFalse();
});

it('legge le impostazioni una volta per associazione e per lavoro, e il lavoro successivo rilegge', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    $beta = $this->createOrg('Circolo Beta');
    config(['saas.refunds.enabled' => false]);
    app()->forgetScopedInstances();
    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'org_features') && str_starts_with(ltrim($query->sql), 'select')) {
            $queries++;
        }
    });

    features()->enabled(Feature::Refunds, $alfa->id);
    features()->enabled(Feature::Funds, $alfa->id);
    features()->enabled(Feature::Refunds, $beta->id);
    expect($queries)->toBe(2);

    // Cambiata da fuori (un'altra richiesta, il pannello): il lavoro successivo la vede.
    DB::table('core.org_features')->insert(['org_id' => $alfa->id, 'feature' => 'refunds', 'value' => 'on']);
    event(new JobProcessing('database', Mockery::mock(Job::class, ['payload' => []]))); // il lavoro successivo parte: le letture si svuotano
    expect(features()->enabled(Feature::Refunds, $alfa->id))->toBeTrue()
        ->and(features()->enabled(Feature::Refunds, $beta->id))->toBeFalse();
});

it('conta i dati delle funzioni dell\'associazione per l\'avviso del pannello', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    $this->orgContext()->run($alfa->id, function (): void {
        Person::create(['first_name' => 'Carla', 'last_name' => 'Rossi'])->delete();
    });

    $counts = features()->dataCounts($alfa->id);
    expect($counts['person_delete'] ?? null)->toBe(1)
        ->and($counts['funds'] ?? null)->toBe(0)
        ->and($counts)->toHaveKeys(['credits', 'lessons_billing', 'funds', 'volunteer_refunds', 'ledger_attachments', 'fund_watch', 'person_delete'])
        ->and($this->orgContext()->current())->toBeNull();
});
