<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\VitaAssociativa\Contracts\PublicLife;
use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Models\Document;
use App\Modules\VitaAssociativa\Rules\DocumentRules;
use Illuminate\Support\Str;

/** Vedi PublicLife. */
final readonly class PublicLifeService implements PublicLife
{
    public function __construct(private OrgContext $context, private AddOns $addOns, private EncryptedFiles $files) {}

    public function documents(): array
    {
        if (! $this->on()) {
            return [];
        }
        $out = [];
        foreach (Document::query()->whereNull('deleted_at')->where('visibility', DocumentRules::PUBLIC)->orderBy('category')->orderByDesc('doc_date')->orderBy('title')->limit(200)->get() as $d) {
            $out[] = [
                'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'date' => $d->doc_date?->format('Y-m-d'),
                'description' => $d->description, 'extension' => DocumentRules::extension($d->file_name), 'size' => $d->file_size,
            ];
        }

        return $out;
    }

    public function documentFile(string $id): ?array
    {
        $d = $this->on() && Str::isUuid($id) ? Document::query()->whereNull('deleted_at')->where('visibility', DocumentRules::PUBLIC)->find($id) : null;
        if ($d === null || $d->file_path === null) {
            return null;
        }
        $file = new StoredFile($d->file_path, $d->file_name, $d->file_mime, $d->file_size, $d->file_sha256);

        return [
            'bytes' => $this->files->read($this->context->require()->id, $file),
            'name' => DocumentRules::downloadName($d->title, $d->file_name),
            'mime' => DocumentRules::SERVE_AS[DocumentRules::extension($d->file_name)] ?? 'application/octet-stream',
        ];
    }

    public function conventions(): array
    {
        if (! $this->on()) {
            return [];
        }
        $today = now('Europe/Rome')->toDateString();
        $rows = Convention::query()->whereNull('deleted_at')->whereNull('archived_at')->where('is_public', true)->orderBy('category')->orderBy('name')->limit(200)->get();
        $out = [];
        foreach ($rows as $c) {
            $from = $c->valid_from?->format('Y-m-d');
            $to = $c->valid_to?->format('Y-m-d');
            if (($from !== null && $from > $today) || ($to !== null && $to < $today)) {
                continue;
            }
            $out[] = [
                'name' => $c->name, 'category' => $c->category, 'benefit' => $c->benefit, 'terms' => $c->terms, 'address' => $c->address,
                'phone' => $c->phone, 'email' => $c->email, 'website' => $c->website, 'valid_to' => $to,
            ];
        }

        return $out;
    }

    private function on(): bool
    {
        return $this->addOns->enabled(Feature::AssociationLife, $this->context->require()->id);
    }
}
