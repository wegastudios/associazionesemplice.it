<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\VitaAssociativa\Retention\DocumentsRetention;
use App\Modules\VitaAssociativa\Services\DocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Documenti della vita associativa a fine conservazione: il file sparisce, la riga resta come traccia. Dati inventati.

it('perde il file e tiene la riga con la traccia', function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $org = $this->createOrg('Circolo Alfa');
    $this->orgContext()->run($org->id, function (): void {
        $doc = app(DocumentService::class)->save(null, ['title' => 'Statuto', 'visibility' => 'members', 'doc_date' => '2020-03-01'], UploadedFile::fake()->createWithContent('statuto.pdf', '%PDF-1.4 statuto'));
        $path = (string) $doc->file_path;
        expect(Storage::disk('org_files')->exists($path))->toBeTrue();

        $source = app(DocumentsRetention::class);
        $docs = iterator_to_array($source->documents(), false);
        expect($docs)->toHaveCount(1)->and($docs[0]->date->toDateString())->toBe('2020-03-01');
        expect($source->forget([$doc->id]))->toBe(1)->and(iterator_to_array($source->documents(), false))->toBe([])
            ->and($source->forget([$doc->id]))->toBe(0);
        $row = DB::table('app.documents')->where('id', $doc->id)->first(['title', 'file_path', 'deleted_at', 'file_expired_at']);
        expect($row?->title)->toBe('Statuto')->and($row?->file_path)->toBeNull()->and($row?->file_expired_at)->not->toBeNull()
            ->and(Storage::disk('org_files')->exists($path))->toBeFalse()
            ->and(DB::table('audit.log')->where('action', 'life.documents_expired')->exists())->toBeTrue();
    });
    Storage::disk('org_files')->deleteDirectory('/');
});
