<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Retention\SignedMinutesRetention;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Verbale firmato (add-on Vita associativa). File e dati inventati.

beforeEach(function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', ['kind' => 'assembly', 'meeting_date' => '2099-04-10', 'title' => 'Rendiconto', 'body' => "Si approva.\nAll'unanimità."])->assertRedirect();
    $this->minute = $this->orgContext()->run($this->org->id, fn (): string => Minute::query()->sole()->id);
    $this->url = "/gestionale/vita-associativa/verbali/{$this->minute}/firmato";
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

function signedPdfFile(string $name = 'verbale.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.7\n<< /Type /Sig /ByteRange [0 1 2 3] /Name (MARIO ROSSI) /M (D:20990411) >>\n%%EOF");
}

function scanFile(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('scansione.png', "\x89PNG\r\n\x1a\nscansione");
}

/** @return array<string, mixed> */
function signedRow(object $test): array
{
    return app(OrgContext::class)->run($test->org->id, fn (): array => Minute::query()->sole()->getAttributes());
}

function closeYear2099(object $test): void
{
    app(OrgContext::class)->run($test->org->id, function (): void {
        DB::table('app.fiscal_years')->where('year', 2099)->exists() || DB::table('app.fiscal_years')->insert([
            'org_id' => app(OrgContext::class)->require()->id, 'year' => 2099, 'starts_on' => '2099-01-01', 'ends_on' => '2099-12-31', 'status' => 'open',
        ]);
        DB::table('app.fiscal_years')->where('year', 2099)->update(['status' => 'closed', 'closed_at' => now()]);
    });
}

it('stampa il PDF del verbale da firmare', function (): void {
    $response = $this->actingAs($this->anna)->get("/gestionale/vita-associativa/verbali/{$this->minute}/stampa.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF-1.4')->toContain('Verbale n. 1/2099')->toContain('Il presidente');
});

it('carica, apre, sostituisce e toglie il verbale firmato', function (): void {
    $this->actingAs($this->anna)->post($this->url, ['signed' => signedPdfFile()])->assertSessionHasNoErrors();
    $row = signedRow($this);
    $first = (string) $row['signed_path'];
    expect($row['signed_kind'])->toBe('digital')->and($row['signed_info'])->toBe('MARIO ROSSI · 11/04/2099')
        ->and(strlen((string) $row['signed_sha256']))->toBe(64)->and(Storage::disk('org_files')->exists($first))->toBeTrue()
        ->and(Storage::disk('org_files')->get($first))->not->toContain('MARIO ROSSI');
    expect($this->actingAs($this->anna)->get($this->url)->assertOk()->streamedContent())->toContain('MARIO ROSSI');

    $this->actingAs($this->anna)->post($this->url, ['signed' => scanFile()])->assertSessionHasNoErrors();
    $second = (string) signedRow($this)['signed_path'];
    expect(signedRow($this)['signed_kind'])->toBe('hand')->and(Storage::disk('org_files')->exists($first))->toBeFalse()
        ->and(Storage::disk('org_files')->exists($second))->toBeTrue();

    $this->actingAs($this->anna)->post("{$this->url}/togli")->assertSessionHasNoErrors();
    expect(signedRow($this)['signed_path'])->toBeNull()->and(Storage::disk('org_files')->exists($second))->toBeFalse();
    $this->actingAs($this->anna)->get($this->url)->assertNotFound();
});

it('rifiuta i file che non sono PDF o foto', function (): void {
    $this->actingAs($this->anna)->post($this->url, ['signed' => UploadedFile::fake()->createWithContent('verbale.docx', "PK\x03\x04")])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post($this->url)->assertSessionHasErrors('form');

    expect(signedRow($this)['signed_path'])->toBeNull();
});

it('in un anno chiuso il file si carica la prima volta, poi non si cambia e non si toglie', function (): void {
    closeYear2099($this);

    $this->actingAs($this->anna)->post($this->url, ['signed' => scanFile()])->assertSessionHasNoErrors();
    $path = (string) signedRow($this)['signed_path'];
    $this->actingAs($this->anna)->post($this->url, ['signed' => signedPdfFile()])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("{$this->url}/togli")->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/verbali/{$this->minute}/togli")->assertSessionHasErrors('form');

    expect(signedRow($this)['signed_path'])->toBe($path)->and(Storage::disk('org_files')->exists($path))->toBeTrue();
});

it('togliere il verbale cancella anche il file firmato', function (): void {
    $this->actingAs($this->anna)->post($this->url, ['signed' => scanFile()])->assertSessionHasNoErrors();
    $path = (string) signedRow($this)['signed_path'];

    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/verbali/{$this->minute}/togli")->assertSessionHasNoErrors();

    expect(Storage::disk('org_files')->exists($path))->toBeFalse();
});

it('a fine conservazione perde il file e tiene il testo', function (): void {
    $this->actingAs($this->anna)->post($this->url, ['signed' => scanFile()])->assertSessionHasNoErrors();
    $path = (string) signedRow($this)['signed_path'];

    $this->orgContext()->run($this->org->id, function (): void {
        $source = app(SignedMinutesRetention::class);
        $docs = iterator_to_array($source->documents(), false);
        expect($docs)->toHaveCount(1)->and($docs[0]->date->toDateString())->toBe('2099-04-10');
        expect($source->forget([$this->minute]))->toBe(1)->and($source->forget([$this->minute]))->toBe(0);
    });

    $row = signedRow($this);
    expect($row['signed_path'])->toBeNull()->and($row['signed_expired_at'])->not->toBeNull()->and($row['body'])->toContain('Si approva.')
        ->and(Storage::disk('org_files')->exists($path))->toBeFalse();
});
