<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Attività sul sito (add-on Sito): solo quelle con «sul sito» acceso, senza note interne né persone, con le date future
 * e i posti liberi; la locandina è un'immagine nello spazio dell'associazione; la sezione e le rotte esistono solo con
 * l'add-on. Dati inventati.
 */

/** Un'immagine PNG vera di 1×1 punto. */
function tinyPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==', true);
}

/** @return array{0: string, 1: string} attività sul sito e attività interna */
function publicActivities(string $orgId): array
{
    $site = Str::uuid7()->toString();
    $internal = Str::uuid7()->toString();
    DB::table('app.activities')->insert([
        ['org_id' => $orgId, 'id' => $site, 'kind' => 'event', 'name' => 'Serata di tango', 'social_year' => now()->format('Y'), 'fee_cents' => 1000,
            'notes' => 'Nota interna da non pubblicare', 'location' => 'Sala grande', 'on_site' => true, 'public_description' => 'Lezione aperta a tutti.'],
        ['org_id' => $orgId, 'id' => $internal, 'kind' => 'event', 'name' => 'Riunione del consiglio', 'social_year' => now()->format('Y'), 'fee_cents' => 0,
            'notes' => null, 'location' => null, 'on_site' => false, 'public_description' => null],
    ]);
    $future = Str::uuid7()->toString();
    DB::table('app.activity_sessions')->insert([
        ['org_id' => $orgId, 'id' => $future, 'activity_id' => $site, 'session_date' => now()->addDays(5)->toDateString(), 'start_time' => '21:00', 'capacity' => 10],
        ['org_id' => $orgId, 'id' => Str::uuid7()->toString(), 'activity_id' => $site, 'session_date' => now()->subDays(5)->toDateString(), 'start_time' => '21:00', 'capacity' => 10],
    ]);
    $person = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'type' => 'ordinary'])->id;
    DB::table('app.session_bookings')->insert(['org_id' => $orgId, 'id' => Str::uuid7()->toString(), 'session_id' => $future, 'person_id' => $person, 'status' => 'booked']);

    return [$site, $internal];
}

it('dà solo le attività sul sito, con date future e posti liberi, senza note interne né persone', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');

    $this->orgContext()->run($org->id, function () use ($org): void {
        [$site] = publicActivities($org->id);
        $all = app(PublicActivities::class)->all();

        expect($all)->toHaveCount(1)
            ->and($all[0]['id'])->toBe($site)
            ->and($all[0]['description'])->toBe('Lezione aperta a tutti.')
            ->and($all[0]['price_cents'])->toBe(1000)
            ->and($all[0]['sessions'])->toHaveCount(1)
            ->and($all[0]['sessions'][0]['free_seats'])->toBe(9)
            ->and($all[0]['has_poster'])->toBeFalse()
            ->and(json_encode($all, JSON_THROW_ON_ERROR))->not->toContain('Nota interna')->not->toContain('Rossi');

        expect(app(PublicActivities::class)->changedSince(now()->subHour()))->toContain($site);
    });
});

it('la sezione «Sul sito» e le sue rotte esistono solo con l\'add-on; la locandina si mette e si toglie', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');
    $anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($org, $anna, OrgRole::Owner);
    [$site] = $this->orgContext()->run($org->id, fn (): array => publicActivities($org->id));
    $poster = fn (): UploadedFile => UploadedFile::fake()->createWithContent('locandina.png', tinyPng());

    config(['saas.site.enabled' => false]);
    $this->actingAs($anna)->get("/gestionale/attivita/{$site}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('site', null));
    $this->actingAs($anna)->post("/gestionale/attivita/{$site}/sito", ['on_site' => '1'])->assertNotFound();

    // Associazione senza abbonamento dal portale: con l'interruttore acceso decide solo quello.
    config(['saas.site.enabled' => true]);
    app()->forgetScopedInstances();
    $this->actingAs($anna)->post("/gestionale/attivita/{$site}/sito", ['on_site' => '1', 'description' => 'Per principianti.', 'poster' => $poster()])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($anna)->get("/gestionale/attivita/{$site}")->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('site.on_site', true)->where('site.description', 'Per principianti.')->where('site.has_poster', true));
    $this->actingAs($anna)->get("/gestionale/attivita/{$site}/sito/locandina")->assertOk();

    $this->orgContext()->run($org->id, function () use ($site): void {
        $file = app(PublicActivities::class)->poster($site);
        expect($file['mime'] ?? null)->toBe('image/png')
            ->and($file['bytes'] ?? null)->toBe(tinyPng());
    });

    // Un file che non è un'immagine si rifiuta; la locandina si toglie.
    $this->actingAs($anna)->post("/gestionale/attivita/{$site}/sito", ['on_site' => '1', 'poster' => UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4 prova')])
        ->assertSessionHasErrors('site');
    $this->actingAs($anna)->post("/gestionale/attivita/{$site}/sito", ['on_site' => '0', 'remove_poster' => '1'])->assertSessionHasNoErrors();
    $this->orgContext()->run($org->id, function () use ($site): void {
        expect(app(PublicActivities::class)->poster($site))->toBeNull()
            ->and(app(PublicActivities::class)->all())->toBe([]);
    });
});
