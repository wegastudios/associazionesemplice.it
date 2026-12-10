<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\MissionReport;
use App\Modules\Contabilita\Advanced\MissionReportAddOnData;
use App\Modules\Contabilita\Advanced\MissionReportDataExport;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Relazione di missione (Mod. C, titolare 9/12/2026): modello da compilare per anno. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-06-15 10:00:00'));
    config(['saas.double_entry.enabled' => true, 'saas.mission_report.enabled' => true]);
    $this->org = $this->createOrg('Circolo Missione');
});

it('salva, svuota un punto, ignora punti che non esistono; anno chiuso non si cambia; ritiro dell\'add-on', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(FiscalYearService::class)->yearFor('2027-03-01');
        $report = app(MissionReport::class);

        $report->save(2027, ['generali' => '  Circolo culturale, sezione APS.  ', 'avanzo' => 'Avanzo a riserva.', 'a_caso' => 'niente']);
        expect($report->texts(2027))->toHaveCount(count(MissionReport::SECTIONS))
            ->and($report->texts(2027)['generali'])->toBe('Circolo culturale, sezione APS.')
            ->and($report->count())->toBe(2);

        $report->save(2027, ['avanzo' => '']);
        expect($report->texts(2027)['avanzo'])->toBe('')->and($report->count())->toBe(1)
            ->and(fn () => $report->save(2027, ['generali' => str_repeat('a', MissionReport::MAX_LENGTH + 1)]))->toThrow(LedgerError::class, 'troppo lungo');

        app(FiscalYearService::class)->close(2027, true);
        expect(fn () => $report->save(2027, ['generali' => 'Cambiato']))->toThrow(LedgerError::class, 'chiuso')
            ->and($report->texts(2027)['generali'])->toBe('Circolo culturale, sezione APS.');

        $data = app(MissionReportAddOnData::class);
        expect($data->count())->toBe(1)->and($data->purge())->toBe(1)->and($report->count())->toBe(0);
    });
});

it('la pagina: legge, salva, esportazione; spenta non c\'è', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, static fn (): int => app(FiscalYearService::class)->yearFor('2027-03-01'));

    $this->actingAs($op)->get('/gestionale/relazione-di-missione')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/RelazioneMissione')
        ->where('year', 2027)->has('sections', count(MissionReport::SECTIONS))->where('closed', false)->where('canEdit', true));

    $this->actingAs($op)->put('/gestionale/relazione-di-missione/2027', ['texts' => ['generali' => 'Associazione di promozione sociale.']])
        ->assertSessionHas('success', 'Relazione di missione salvata.');
    $this->actingAs($op)->get('/gestionale/relazione-di-missione?anno=2027')->assertInertia(fn (Assert $page) => $page->where('sections.0.body', 'Associazione di promozione sociale.'));

    $files = $this->orgContext()->run($this->org->id, fn (): array => app(MissionReportDataExport::class)->files(new Operator($op->id, $this->org->id, $this->org->name, OrgRole::Owner)));
    expect($files)->toHaveKey('contabilita-avanzata/relazione-di-missione-2027.csv')
        ->and($files['contabilita-avanzata/relazione-di-missione-2027.csv'])->toContain('Associazione di promozione sociale.');

    config(['saas.mission_report.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/relazione-di-missione')->assertNotFound();
});
