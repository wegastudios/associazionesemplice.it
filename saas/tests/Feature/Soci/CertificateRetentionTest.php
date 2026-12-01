<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\MedicalCertificate;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\CertificateRetention;
use App\Modules\Soci\Services\CertificateService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Conservazione dei certificati medici (dal plugin, CertificateRetention), dietro SAAS_PERSON_DELETE. Dati inventati.
// Anna: un certificato vecchio sostituito da uno nuovo iniziato il 01/11/2026. Bruno: scaduto il 30/09/2025, senza seguito.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-10 10:00:00'));
    config(['saas.person_delete.enabled' => true]);
    $this->org = $this->createOrg('Circolo Epsilon');
    $this->user = $this->createUser('titolare-epsilon@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->user, OrgRole::Owner);
    [$this->old, $this->new, $this->expired] = $this->orgContext()->run($this->org->id, function (): array {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri']);
        $certs = app(CertificateService::class);
        $file = static fn (string $name): UploadedFile => UploadedFile::fake()->createWithContent($name, '%PDF-1.4 '.$name);

        return [
            $certs->add($anna->id, ['kind' => 'agonistic', 'issued_on' => '2025-11-20', 'expires_on' => '2026-11-19', 'doctor' => 'Dr. Bianchi'], $file('vecchio.pdf')),
            $certs->add($anna->id, ['kind' => 'agonistic', 'issued_on' => '2026-11-01', 'expires_on' => '2027-10-31'], $file('nuovo.pdf')),
            $certs->add($bruno->id, ['kind' => 'non_agonistic', 'issued_on' => '2024-10-01', 'expires_on' => '2025-09-30']),
        ];
    });
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

/** @return array<string, array{id: string, person_id: string, expires_on: string, reason: string, due: string}> */
function retentionCandidates(string $orgId, string $today, int $ahead = 0): array
{
    return test()->orgContext()->run($orgId, fn (): array => app(CertificateRetention::class)->candidates($today, $ahead));
}

it('cancella il certificato sostituito 30 giorni dopo l\'inizio del nuovo, lasciando una traccia vuota', function (): void {
    $soon = retentionCandidates($this->org->id, '2026-11-10', 30);
    expect($soon[$this->old->id])->toMatchArray(['reason' => 'replaced', 'due' => '2026-12-01'])
        ->and(array_key_exists($this->new->id, $soon))->toBeFalse()
        ->and(retentionCandidates($this->org->id, '2026-11-10'))->not->toHaveKey($this->old->id);
    $path = (string) $this->old->file_path;

    $this->travelTo(new DateTimeImmutable('2026-12-01 05:00:00'));
    $this->artisan('saas:people:purge')->assertSuccessful();

    $this->orgContext()->run($this->org->id, function () use ($path): void {
        $row = (array) DB::table('app.medical_certs')->where('id', $this->old->id)->first();
        expect($row['deleted_at'])->not->toBeNull()->and($row['purge_reason'])->toBe('replaced');
        foreach (['kind_enc', 'doctor_enc', 'file_name_enc', 'file_path', 'issued_on', 'expires_on'] as $column) {
            expect($row[$column])->toBeNull($column);
        }
        expect(Storage::disk('org_files')->exists($path))->toBeFalse()
            ->and(MedicalCertificate::query()->find($this->new->id))->not->toBeNull()
            ->and(Storage::disk('org_files')->exists((string) $this->new->file_path))->toBeTrue();
        $details = json_decode((string) DB::table('audit.log')->where('action', 'medical.purged')->where('subject_id', $this->old->id)->value('details'), true);
        unset($details['action_at']);
        expect($details)->toBe(['reason' => 'replaced']);
    });
});

it('cancella lo scaduto senza seguito N mesi dopo la scadenza, con i mesi dell\'impostazione', function (): void {
    expect(retentionCandidates($this->org->id, '2026-11-10')[$this->expired->id])->toMatchArray(['reason' => 'expired', 'due' => '2026-09-30']);

    // Con 24 mesi si cancella il 30/09/2027.
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(CertificateService::KEEP_MONTHS, 24));
    expect(retentionCandidates($this->org->id, '2026-11-10', 30))->not->toHaveKey($this->expired->id)
        ->and(retentionCandidates($this->org->id, '2027-09-30')[$this->expired->id]['due'])->toBe('2027-09-30');

    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(CertificateService::KEEP_MONTHS, 12));
    expect($this->orgContext()->run($this->org->id, fn (): int => app(CertificateRetention::class)->purge('2026-11-10')))->toBe(1);
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.medical_certs')->where('id', $this->expired->id)->value('purge_reason'))->toBe('expired'));
});

it('salva i mesi dei certificati scaduti tra 1 e 120', function (): void {
    $this->actingAs($this->user);
    $form = ['start_month' => 1, 'fee' => '', 'warn_days' => 30];

    $this->post('/gestionale/soci/impostazioni', $form + ['keep_months' => 0])->assertSessionHasErrors('keep_months');
    $this->post('/gestionale/soci/impostazioni', $form + ['keep_months' => 121])->assertSessionHasErrors('keep_months');
    $this->post('/gestionale/soci/impostazioni', $form + ['keep_months' => 36])->assertSessionHasNoErrors();

    $this->orgContext()->run($this->org->id, fn () => expect(app(CertificateService::class)->keepMonths())->toBe(36));
    $this->get('/gestionale/soci/nuovo')->assertInertia(fn (Assert $page) => $page->where('settings.keep_months', 36));
});

it('«Tienilo ancora 12 mesi» rimanda la cancellazione fino a quella data', function (): void {
    $until = $this->orgContext()->run($this->org->id, fn (): string => app(CertificateRetention::class)->keep($this->expired->id, '2026-11-10'));

    expect($until)->toBe('2027-11-10')
        ->and(retentionCandidates($this->org->id, '2026-11-10', 30))->not->toHaveKey($this->expired->id)
        ->and(retentionCandidates($this->org->id, '2027-10-15', 30)[$this->expired->id]['due'])->toBe('2027-11-10')
        ->and($this->orgContext()->run($this->org->id, fn (): int => app(CertificateRetention::class)->purge('2026-11-10')))->toBe(0)
        // Il 10/11/2027 si cancella, insieme al vecchio certificato di Anna (sostituito, mai tenuto).
        ->and($this->orgContext()->run($this->org->id, fn (): int => app(CertificateRetention::class)->purge('2027-11-10')))->toBe(2);
});

it('mostra l\'avviso in cima alla pagina, con «Tienilo ancora 12 mesi»', function (): void {
    $this->actingAs($this->user);
    $reads = fn (): int => $this->orgContext()->run($this->org->id, fn (): int => DB::table('audit.log')->where('action', 'health.read')->count());
    $before = $reads();

    $this->get('/gestionale/certificati')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Soci/Certificati')
        ->has('retention', 2)
        ->where('keepMonths', 12)
        ->where('retention.0.person', 'Neri Bruno')->where('retention.0.reason_label', 'Scaduto e non più richiesto')->where('retention.0.due', '30/09/2026')
        ->where('retention.0.expires_on', '30/09/2025')
        ->where('retention.1.person', 'Verdi Anna')->where('retention.1.kind', 'Agonistico')->where('retention.1.reason_label', 'C\'è un certificato più recente')
        ->where('retention.1.due', '01/12/2026'));
    // Il tipo è un dato sanitario: leggerlo finisce nel registro.
    expect($reads())->toBeGreaterThan($before);

    $this->post("/gestionale/certificati/{$this->old->id}/tieni")->assertSessionHas('status', 'Il certificato resta fino al 10/11/2027.');
    $this->get('/gestionale/certificati')->assertInertia(fn (Assert $page) => $page->has('retention', 1)->where('retention.0.person', 'Neri Bruno'));
});

it('con l\'interruttore spento niente avviso, niente «Tienilo» e niente pulizia notturna', function (): void {
    config(['saas.person_delete.enabled' => false]);
    $this->actingAs($this->user);

    $this->get('/gestionale/certificati')->assertInertia(fn (Assert $page) => $page->where('retention', [])->where('keepMonths', null));
    $this->post("/gestionale/certificati/{$this->old->id}/tieni")->assertNotFound();
    $this->artisan('saas:people:purge')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => expect(MedicalCertificate::query()->find($this->expired->id))->not->toBeNull());
});
