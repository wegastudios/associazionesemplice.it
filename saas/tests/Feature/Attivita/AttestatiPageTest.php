<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\AttestatoMail;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Pagina degli attestati di un'attività: impostazioni e chi ne ha diritto. Dati inventati.

beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $this->activity = (string) Str::uuid7();
    $this->orgContext()->run($this->alfa->id, function (): void {
        DB::table('app.activities')->insert(['org_id' => $this->alfa->id, 'id' => $this->activity, 'kind' => 'course', 'name' => 'Yoga', 'social_year' => '2025', 'created_at' => now(), 'updated_at' => now()]);
        $this->bravo = Person::create(['type' => 'founder', 'first_name' => 'Franca', 'last_name' => 'Fondatrice'])->id;
        $this->saltuario = Person::create(['type' => 'founder', 'first_name' => 'Gino', 'last_name' => 'Garante'])->id;
        $rows = [];
        foreach (['2025-01-10', '2025-01-17', '2025-01-24', '2025-01-31'] as $i => $d) {
            $rows[] = ['org_id' => $this->alfa->id, 'activity_id' => $this->activity, 'lesson_date' => $d, 'person_id' => $this->bravo, 'present' => true];
            $rows[] = ['org_id' => $this->alfa->id, 'activity_id' => $this->activity, 'lesson_date' => $d, 'person_id' => $this->saltuario, 'present' => $i === 0];
        }
        DB::table('app.attendance')->insert($rows);
    });
});

it('mostra chi ha diritto all\'attestato in base alla soglia', function (): void {
    $this->actingAs($this->anna)->get("/gestionale/attivita/{$this->activity}/attestati")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Attivita/Attestati')->where('settings.min_pct', 75)->where('period.from', '2025-01-01')->where('period.to', '2025-12-31')
        ->has('people', 2)->where('people.0.name', 'Fondatrice Franca')->where('people.0.reaches', true)->where('people.0.eligible', true)
        ->where('people.1.reaches', false)->where('people.1.needed', 3));
});

it('salva le impostazioni e rifiuta un firmatario che non esiste', function (): void {
    $this->actingAs($this->anna)->put("/gestionale/attivita/{$this->activity}/attestati", ['enabled' => 1, 'signers' => 'both', 'signer_person_id' => $this->bravo, 'min_pct' => 25])->assertRedirect();
    $this->actingAs($this->anna)->get("/gestionale/attivita/{$this->activity}/attestati")->assertInertia(fn (Assert $page) => $page
        ->where('settings.enabled', 1)->where('settings.signers', 'both')->where('settings.min_pct', 25)->where('signerName', 'Fondatrice Franca')->where('people.1.reaches', true));
    $this->actingAs($this->anna)->put("/gestionale/attivita/{$this->activity}/attestati", ['signer_person_id' => (string) Str::uuid7()])->assertSessionHasErrors('form');
});

it('un periodo scelto restringe il conteggio', function (): void {
    $this->actingAs($this->anna)->get("/gestionale/attivita/{$this->activity}/attestati?dal=2025-01-01&al=2025-01-10")->assertInertia(fn (Assert $page) => $page
        ->where('people.1.totale', 1)->where('people.1.reaches', true));
});

it('rilascia l\'attestato a chi ne ha diritto e lo scarica in PDF', function (): void {
    $url = "/gestionale/attivita/{$this->activity}/attestati";
    $form = ['person_id' => $this->bravo, 'from' => '2025-01-01', 'to' => '2025-12-31'];
    // Spento: non si rilascia.
    $this->actingAs($this->anna)->post("{$url}/rilascia", $form)->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->put($url, ['enabled' => 1, 'min_pct' => 75])->assertRedirect();
    // Chi non raggiunge la soglia non lo riceve.
    $this->actingAs($this->anna)->post("{$url}/rilascia", ['person_id' => $this->saltuario] + $form)->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("{$url}/rilascia", $form)->assertRedirect()->assertSessionHas('status', 'Attestato rilasciato: n. '.'1/'.now('Europe/Rome')->format('Y').'.');
    $this->actingAs($this->anna)->post("{$url}/rilascia", $form)->assertSessionHas('status');

    $id = $this->actingAs($this->anna)->get($url)->viewData('page')['props']['people'][0]['issued']['id'];
    $res = $this->actingAs($this->anna)->get("{$url}/{$id}.pdf")->assertOk();
    expect($res->headers->get('Content-Type'))->toBe('application/pdf')->and(substr((string) $res->getContent(), 0, 4))->toBe('%PDF');
    $this->actingAs($this->anna)->get("{$url}/".(string) Str::uuid7().'.pdf')->assertNotFound();
});

it('manda l\'attestato per email, solo con i contatti della segreteria e l\'email della persona', function (): void {
    $url = "/gestionale/attivita/{$this->activity}/attestati";
    $this->actingAs($this->anna)->put($url, ['enabled' => 1, 'min_pct' => 75])->assertRedirect();
    $this->actingAs($this->anna)->post("{$url}/rilascia", ['person_id' => $this->bravo, 'from' => '2025-01-01', 'to' => '2025-12-31'])->assertRedirect();
    $id = $this->actingAs($this->anna)->get($url)->viewData('page')['props']['people'][0]['issued']['id'];

    Mail::fake();
    // Senza email in anagrafica non parte.
    $this->actingAs($this->anna)->post("{$url}/{$id}/invia")->assertSessionHasErrors('form');
    $this->orgContext()->run($this->alfa->id, fn () => Person::query()->whereKey($this->bravo)->update(['email' => 'franca@example.com']));
    // Senza i contatti della segreteria non parte.
    $this->actingAs($this->anna)->post("{$url}/{$id}/invia")->assertSessionHasErrors('form');
    Mail::assertNothingSent();

    $this->orgContext()->run($this->alfa->id, function (): void {
        app(OrgSettings::class)->set('ente.email', 'segreteria@alfa.example');
        app(OrgSettings::class)->set('ente.phone', '06 1234567');
    });
    $this->actingAs($this->anna)->post("{$url}/{$id}/invia")->assertSessionHas('status', 'Attestato mandato a franca@example.com.');
    Mail::assertSent(AttestatoMail::class, fn (AttestatoMail $m): bool => $m->hasTo('franca@example.com') && count($m->attachments()) === 1 && $m->hasReplyTo('segreteria@alfa.example'));
    $this->actingAs($this->anna)->post("{$url}/".(string) Str::uuid7().'/invia')->assertNotFound();
});

it('il modello generale cambia testo e riga in fondo dei PDF, e si toglie la riga con un campo vuoto', function (): void {
    $url = "/gestionale/attivita/{$this->activity}/attestati";
    $this->actingAs($this->anna)->get($url)->assertInertia(fn (Assert $page) => $page->where('canTemplate', true)->where('template.footer', 'Attestato di partecipazione rilasciato dall\'associazione. Non costituisce titolo formativo riconosciuto.'));
    $this->actingAs($this->anna)->put($url, ['enabled' => 1, 'min_pct' => 75])->assertRedirect();
    $this->actingAs($this->anna)->post("{$url}/rilascia", ['person_id' => $this->bravo, 'from' => '2025-01-01', 'to' => '2025-12-31'])->assertRedirect();
    $this->actingAs($this->anna)->put('/gestionale/attivita/attestati/modello', ['text' => 'Complimenti {nome} per «{attivita}».', 'footer' => 'Riga mia'])->assertRedirect();
    $id = $this->actingAs($this->anna)->get($url)->viewData('page')['props']['people'][0]['issued']['id'];
    $pdf = (string) $this->actingAs($this->anna)->get("{$url}/{$id}.pdf")->assertOk()->getContent();
    expect($pdf)->toContain('Complimenti Franca')->toContain('Riga mia');

    $this->actingAs($this->anna)->put('/gestionale/attivita/attestati/modello', ['text' => '', 'footer' => ''])->assertRedirect();
    $this->actingAs($this->anna)->get($url)->assertInertia(fn (Assert $page) => $page->where('template.footer', '')->where('template.text', fn ($t) => str_starts_with((string) $t, 'Si attesta')));
});
