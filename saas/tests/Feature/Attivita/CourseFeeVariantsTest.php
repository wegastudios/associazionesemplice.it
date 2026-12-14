<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;

// Varianti del contributo dei corsi (come set_enrollment_price ed enrollment_price del plugin). Dati inventati.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Theta');
});

function variantCourse(): Activity
{
    return app(ActivityService::class)->save(null, [
        'name' => 'Pilates', 'kind' => 'course', 'social_year' => now()->format('Y'), 'billing' => 'monthly', 'fee_cents' => 3000,
        'price_lists' => SessionRules::parsePriceLists("Secondo corso 20,00\nFamiglia 25,00"),
    ]);
}

it('la variante scelta dalla segreteria cambia il contributo dell\'iscritto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ActivityService::class);
        $course = variantCourse();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        $s->enroll($course->id, $anna->id, now()->format('Y-m'));
        $key = $course->price_lists[0]['key'];

        expect($s->status($course)[0]['fee'])->toBe(3000);
        $s->setEnrollmentPrice($course->id, $anna->id, $key, '  fratello iscritto a judo ');
        $row = $s->status($course->refresh())[0];
        expect($row['fee'])->toBe(2000)
            ->and($row['variant'])->toBe('Secondo corso')
            ->and($row['fee_note'])->toBe('fratello iscritto a judo');

        $s->setEnrollmentPrice($course->id, $anna->id, '', null);
        expect($s->status($course)[0]['fee'])->toBe(3000)
            ->and(fn () => $s->setEnrollmentPrice($course->id, $anna->id, 'non-esiste', null))->toThrow(ActivityError::class, 'Variante del contributo non trovata');
    });
});

it('la segreteria salva la variante dalla scheda del corso', function (): void {
    $user = $this->createUser('titolare-theta@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Owner);
    [$course, $anna] = $this->orgContext()->run($this->org->id, function (): array {
        $course = variantCourse();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        app(ActivityService::class)->enroll($course->id, $anna->id, now()->format('Y-m'));

        return [$course, $anna];
    });

    $this->actingAs($user)->post("/gestionale/attivita/{$course->id}/iscrizioni/{$anna->id}/contributo", ['price_list' => $course->price_lists[1]['key'], 'fee_note' => ''])
        ->assertSessionHasNoErrors();
    $this->orgContext()->run($this->org->id, fn () => expect(app(ActivityService::class)->status($course)[0]['fee'])->toBe(2500));
});
