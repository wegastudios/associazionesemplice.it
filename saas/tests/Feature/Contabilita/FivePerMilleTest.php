<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Fiscal\FivePerMilleAddOnData;
use App\Modules\Contabilita\Fiscal\FivePerMilleService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Org\OrgFiscalRules;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// 5 per mille (add-on Fiscale, dal plugin FivePerMille). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-06-15 10:00:00'));
    config(['saas.five_per_mille.enabled' => true]);
    $this->org = $this->createOrg('Circolo Cinque');
});

it('registro: contributo, doppione, rendiconto, trasmissione, pubblicazione, avvisi e cancellazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(FivePerMilleService::class);

        expect(fn () => $s->add(2005, '100,00', 0, '2026-01-10'))->toThrow(LedgerError::class, 'Indica l\'anno di imposta')
            ->and(fn () => $s->add(2024, '0', 0, '2026-01-10'))->toThrow(LedgerError::class, 'Indica l\'importo ricevuto.')
            ->and(fn () => $s->add(2024, '100,00', 0, '2026-07-01'))->toThrow(LedgerError::class, 'La data dell\'accredito non può essere futura.');

        $small = $s->add(2023, '850,00', 31, '2025-07-20');
        $big = $s->add(2024, '25.000,00', 900, '2026-05-02');
        expect(fn () => $s->add(2024, '10,00', 0, '2026-05-02'))->toThrow(LedgerError::class, 'Il 5 per mille dell\'anno 2024 è già registrato.')
            ->and(array_column($s->all(), 'tax_year'))->toBe([2024, 2023]);

        // Il 2023 (accreditato il 20/7/2025) ha il rendiconto in scadenza il 20/7/2026.
        expect($s->alerts())->toBe([['tax_year' => 2023, 'status' => 'due_soon', 'due' => '2026-07-20', 'todo' => 'rendiconto']]);

        expect(fn () => $s->mark($big, 'sent', '2026-06-01'))->toThrow(LedgerError::class, 'Registra prima il rendiconto.')
            ->and(fn () => $s->report($big, '2026-04-01', 'Prima'))->toThrow(LedgerError::class, 'Il rendiconto non può essere prima dell\'accredito.');
        $s->report($big, '2026-06-10', 'Acquisto dei leggii e affitto della sala prove.');
        $alerts = $s->alerts();
        expect(array_column($alerts, 'todo'))->toBe(['trasmissione', 'pubblicazione', 'rendiconto'])
            ->and($alerts[0]['due'])->toBe('2027-06-01');

        $s->mark($big, 'sent', '2026-06-12');
        expect(fn () => $s->mark($big, 'published', '2026-06-13', 'non-un-indirizzo'))->toThrow(LedgerError::class, 'Indirizzo della pagina non valido.');
        $s->mark($big, 'published', '2026-06-13', 'https://circolo.example.org/trasparenza');
        expect($s->get($big))->toMatchArray(['sent_on' => '2026-06-12', 'published_on' => '2026-06-13', 'published_url' => 'https://circolo.example.org/trasparenza'])
            ->and(array_column($s->alerts(), 'tax_year'))->toBe([2023]);

        expect(fn () => $s->delete($big))->toThrow(LedgerError::class, 'Un contributo già rendicontato non si elimina');
        $s->delete($small);
        expect($s->all())->toHaveCount(1)
            ->and(app(FivePerMilleAddOnData::class)->count())->toBe(1)
            ->and(app(FivePerMilleAddOnData::class)->purge())->toBe(1)
            ->and($s->all())->toBe([]);
    });
});

it('messaggio per i soci: standard con nome e codice fiscale, oppure quello dell\'associazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(FivePerMilleService::class);
        expect($s->taxCode())->toBe('');
        app(OrgSettings::class)->set('ente.tax_code', '91234560123');
        expect($s->text())->toContain('Circolo Cinque')->toContain('91234560123');
        $s->saveText('Il tuo 5 per mille a {associazione}: {codice_fiscale}');
        expect($s->text())->toBe('Il tuo 5 per mille a Circolo Cinque: 91234560123');
        $s->saveText('  ');
        expect($s->customText())->toBe('');
    });
});

it('le pagine: spente rispondono 404; accese mostrano il registro e salvano', function (): void {
    $op = $this->createUser('segreteria@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);

    config(['saas.five_per_mille.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/cinque-per-mille')->assertNotFound();
    config(['saas.five_per_mille.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/cinque-per-mille')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/CinquePerMille')
        ->where('rows', [])->where('suggestedYear', 2024)->where('taxCodeMissing', true)->where('canEdit', true)->where('reminders', true));
    // Promemoria in Bacheca: accesi di partenza, l'ente li spegne e li riaccende.
    $this->actingAs($op)->put('/gestionale/cinque-per-mille/promemoria', ['on' => false])->assertSessionHas('success', 'Promemoria del 5 per mille spenti.');
    expect($this->orgContext()->run($this->org->id, static fn (): bool => app(FivePerMilleService::class)->remindersOn()))->toBeFalse();
    $this->actingAs($op)->put('/gestionale/cinque-per-mille/promemoria', ['on' => true])->assertSessionHas('success', 'Promemoria del 5 per mille accesi.');
    expect($this->orgContext()->run($this->org->id, static fn (): bool => app(FivePerMilleService::class)->remindersOn()))->toBeTrue();
    $this->actingAs($op)->post('/gestionale/cinque-per-mille', ['tax_year' => 2024, 'amount' => '1.200,00', 'choices' => 40, 'received_on' => '2026-05-02'])
        ->assertRedirect()->assertSessionHas('success', 'Contributo registrato.');
    $id = $this->orgContext()->run($this->org->id, static fn (): mixed => DB::table('app.five_per_mille')->value('id'));
    expect($id)->toBeString();
    $this->actingAs($op)->post("/gestionale/cinque-per-mille/{$id}/rendiconto", ['reported_on' => '2026-06-10', 'report_notes' => 'Spese della sede.'])
        ->assertRedirect()->assertSessionHas('success', 'Rendiconto registrato.');
    $this->actingAs($op)->post("/gestionale/cinque-per-mille/{$id}/pubblicato", ['date' => '2026-06-11', 'url' => ''])
        ->assertRedirect()->assertSessionHas('success', 'Pubblicazione registrata.');
    $this->actingAs($op)->put('/gestionale/cinque-per-mille/messaggio', ['text' => 'Firma per {associazione}'])->assertRedirect();

    $this->actingAs($op)->get('/gestionale/cinque-per-mille')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/CinquePerMille')
        ->where('rows.0.amount', '1.200,00 €')->where('rows.0.status', 'reported')->where('rows.0.must_send', false)
        ->where('rows.0.published_on', '11/06/2026')->where('text', 'Firma per Circolo Cinque'));
    $this->actingAs($op)->delete("/gestionale/cinque-per-mille/{$id}")->assertRedirect()->assertSessionHas('error');
});

it('regole fiscali: la pubblicazione la decide il commercialista, soglia e scadenze dal giorno dell\'accredito', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(FivePerMilleService::class);
        $small = $s->add(2024, '1.500,00', 40, '2026-05-02');
        $s->report($small, '2026-06-10', 'Spese della sede.');
        expect(array_column($s->alerts(), 'todo'))->toBe(['pubblicazione'])
            ->and($s->terms($s->get($small) ?? []))->toMatchArray(['due' => '2027-05-02', 'must_send' => false, 'must_publish' => true]);

        config(['saas.fiscal_rules.enabled' => true]);
        $rules = app(OrgFiscalRules::class);
        $rules->set(ContabilitaFiscalRules::FPM_PUBLISH, false, '2026-01-01');
        $rules->set(ContabilitaFiscalRules::FPM_SEND_THRESHOLD, 100_000, '2026-01-01');
        $rules->set(ContabilitaFiscalRules::FPM_REPORT_MONTHS, 6, '2026-06-01');
        $row = $s->get($small) ?? [];
        // Accreditato il 2/5: i 6 mesi valgono dal 1/6, quindi per questo contributo restano 12.
        expect($s->terms($row))->toMatchArray(['due' => '2027-05-02', 'send_by' => '2027-06-01', 'must_send' => true, 'must_publish' => false])
            ->and(array_column($s->alerts(), 'todo'))->toBe(['trasmissione']);
    });
});
