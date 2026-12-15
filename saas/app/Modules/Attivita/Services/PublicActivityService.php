<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Vedi PublicActivities; in più le scelte della segreteria per il sito: «sul sito», descrizione pubblica, locandina.
 * Ogni cambio scrive site_updated_at, così il sito sa cosa rigenerare anche quando un'attività viene tolta dal sito.
 *
 * @phpstan-import-type PublicActivity from PublicActivities
 * @phpstan-import-type PublicSession from PublicActivities
 */
final readonly class PublicActivityService implements PublicActivities
{
    /** Locandina: solo immagini, al massimo 5 MB (il sito le rimpicciolisce da sé). */
    public const POSTER_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public const POSTER_MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private EncryptedFiles $files,
        private StorageQuota $quota,
        private AuditLog $audit,
        private Features $features,
    ) {}

    public function all(): array
    {
        $rows = $this->connection()->table('app.activities')->where('on_site', true)->whereNull('archived_at')
            ->orderBy('name')->get();
        $sessions = $this->sessions(array_values(array_filter($rows->pluck('id')->all(), is_string(...))));

        $out = [];
        foreach ($rows as $r) {
            if (! is_string($r->id ?? null)) {
                continue;
            }
            $out[] = [
                'id' => $r->id,
                'name' => self::str($r->name ?? null) ?? '',
                'kind' => self::str($r->kind ?? null) ?? '',
                'description' => self::str($r->public_description ?? null),
                'location' => self::str($r->location ?? null),
                'price_cents' => is_numeric($r->fee_cents ?? null) ? (int) $r->fee_cents : 0,
                'guest_price_cents' => is_numeric($r->guest_fee_cents ?? null) ? (int) $r->guest_fee_cents : null,
                'weekdays' => self::weekdays($r->weekdays ?? null),
                'starts_on' => self::str($r->starts_on ?? null),
                'ends_on' => self::str($r->ends_on ?? null),
                'has_poster' => is_string($r->poster_path ?? null),
                'updated_at' => (string) date(DATE_ATOM, (int) strtotime((string) (self::str($r->site_updated_at ?? null) ?? self::str($r->updated_at ?? null) ?? 'now'))),
                'sessions' => $sessions[$r->id] ?? [],
            ];
        }

        return $out;
    }

    public function poster(string $activityId): ?array
    {
        if (! Str::isUuid($activityId)) {
            return null;
        }
        $r = $this->connection()->table('app.activities')->where('id', $activityId)->where('on_site', true)->whereNull('archived_at')->first();
        $file = $r instanceof stdClass ? self::storedPoster($r) : null;
        if ($file === null) {
            return null;
        }

        return ['bytes' => $this->files->read($this->context->require()->id, $file), 'mime' => $file->mime];
    }

    public function changedSince(DateTimeInterface $since): array
    {
        $at = $since->format(DATE_ATOM);
        $ids = $this->connection()->table('app.activities as a')
            ->where(fn (Builder $q): Builder => $q->where('a.on_site', true)->orWhere('a.site_updated_at', '>', $at))
            ->where(fn (Builder $q): Builder => $q->where('a.updated_at', '>', $at)->orWhere('a.site_updated_at', '>', $at)
                ->orWhereExists(fn (Builder $e): Builder => $e->selectRaw('1')->from('app.activity_sessions as s')
                    ->whereColumn('s.activity_id', 'a.id')->where('s.updated_at', '>', $at))
                ->orWhereExists(fn (Builder $e): Builder => $e->selectRaw('1')->from('app.session_bookings as b')
                    ->join('app.activity_sessions as s2', 's2.id', '=', 'b.session_id')
                    ->whereColumn('s2.activity_id', 'a.id')->where('b.updated_at', '>', $at)))
            ->pluck('a.id')->all();

        return array_values(array_filter($ids, is_string(...)));
    }

    /**
     * «Sul sito» e descrizione pubblica, dalla scheda dell'attività. Con l'interruttore delle richieste dal sito acceso anche
     * le scelte per i non soci ($requests: possono chiedere un posto o l'iscrizione; $approval: la richiesta va approvata;
     * $maxSeats: posti al massimo per richiesta, 0 = il limite generale); null = non cambiano.
     */
    public function update(string $activityId, bool $onSite, ?string $description, ?bool $requests = null, ?bool $approval = null, ?int $maxSeats = null): void
    {
        $description = $description === null ? null : trim($description);
        if ($description !== null && mb_strlen($description) > 3000) {
            throw new ActivityError('La descrizione per il sito può avere al massimo 3.000 caratteri.');
        }
        $values = [
            'on_site' => $onSite,
            'public_description' => $description === '' ? null : $description,
            'site_updated_at' => now(),
        ];
        $details = ['on_site' => $onSite];
        if ($this->features->enabled(Feature::PublicRequests)) {
            if ($requests !== null) {
                $values['site_requests'] = $details['site_requests'] = $requests;
            }
            if ($approval !== null) {
                $values['site_approval'] = $details['site_approval'] = $approval;
            }
            if ($maxSeats !== null) {
                $values['site_max_seats'] = $details['site_max_seats'] = max(0, min(PublicRequests::MAX_SEATS, $maxSeats));
            }
        }
        $updated = $this->connection()->table('app.activities')->where('id', $this->id($activityId))->update($values);
        if ($updated === 0) {
            throw new ActivityError('Attività non trovata.');
        }
        $this->audit->record('activity.site_updated', 'app.activities', $activityId, $details);
    }

    /** Mette o sostituisce la locandina: un'immagine, nello spazio dell'associazione. */
    public function setPoster(string $activityId, UploadedFile $file): void
    {
        $mime = (string) $file->getMimeType();
        if (! in_array($mime, self::POSTER_MIMES, true)) {
            throw new ActivityError('La locandina deve essere un\'immagine JPEG, PNG o WebP.');
        }
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::POSTER_MAX_BYTES) {
            throw new ActivityError('La locandina può pesare al massimo 5 MB.');
        }
        $orgId = $this->context->require()->id;
        $row = $this->connection()->table('app.activities')->where('id', $this->id($activityId))->first();
        if (! $row instanceof stdClass) {
            throw new ActivityError('Attività non trovata.');
        }
        try {
            $this->quota->assertRoom($orgId, $size);
        } catch (StorageFull) {
            throw new ActivityError('Lo spazio dell\'associazione è esaurito: la locandina non è stata salvata.');
        }

        $stored = $this->files->store($orgId, (string) $file->getRealPath(), 'locandina', $mime);
        try {
            $this->connection()->table('app.activities')->where('id', $activityId)->update([
                'poster_path' => $stored->path, 'poster_mime' => $stored->mime, 'poster_size' => $stored->size,
                'poster_sha256' => $stored->sha256, 'site_updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            $this->files->delete($orgId, $stored);
            throw $e;
        }
        $old = self::storedPoster($row);
        if ($old !== null) {
            $this->files->delete($orgId, $old);
        }
        $this->audit->record('activity.poster_set', 'app.activities', $activityId, ['bytes' => $stored->size, 'type' => $stored->mime]);
    }

    public function removePoster(string $activityId): void
    {
        $row = $this->connection()->table('app.activities')->where('id', $this->id($activityId))->first();
        $old = $row instanceof stdClass ? self::storedPoster($row) : null;
        if ($old === null) {
            return;
        }
        $this->connection()->table('app.activities')->where('id', $activityId)->update([
            'poster_path' => null, 'poster_mime' => null, 'poster_size' => null, 'poster_sha256' => null, 'site_updated_at' => now(),
        ]);
        $this->files->delete($this->context->require()->id, $old);
        $this->audit->record('activity.poster_removed', 'app.activities', $activityId);
    }

    /**
     * Le scelte per il sito; `requests` è null con l'interruttore delle richieste dal sito spento (le spunte non si mostrano).
     *
     * @return array{on_site: bool, description: string|null, has_poster: bool, requests: array{enabled: bool, approval: bool, max_seats: int, events: bool, courses: bool}|null}
     */
    public function settings(string $activityId): array
    {
        $r = $this->connection()->table('app.activities')->where('id', $this->id($activityId))
            ->first(['on_site', 'public_description', 'poster_path', 'site_requests', 'site_approval', 'site_max_seats', 'kind']);

        return [
            'on_site' => $r instanceof stdClass && ($r->on_site ?? false) === true,
            'description' => $r instanceof stdClass ? self::str($r->public_description ?? null) : null,
            'has_poster' => $r instanceof stdClass && is_string($r->poster_path ?? null),
            'requests' => $this->features->enabled(Feature::PublicRequests) ? [
                'enabled' => $r instanceof stdClass && ($r->site_requests ?? false) === true,
                'approval' => $r instanceof stdClass && ($r->site_approval ?? false) === true,
                'max_seats' => $r instanceof stdClass && is_numeric($r->site_max_seats ?? null) ? (int) $r->site_max_seats : 0,
                // Le richieste dal sito valgono per gli eventi con prenotazioni (date) e per i corsi.
                'events' => $r instanceof stdClass && ($r->kind ?? null) === 'recurring',
                'courses' => $r instanceof stdClass && ($r->kind ?? null) === 'course',
            ] : null,
        ];
    }

    /** La locandina per l'anteprima nella scheda (solo per chi la gestisce). */
    public function posterFile(string $activityId): ?StoredFile
    {
        $r = $this->connection()->table('app.activities')->where('id', $this->id($activityId))->first();

        return $r instanceof stdClass ? self::storedPoster($r) : null;
    }

    /**
     * @param  list<string>  $activityIds
     * @return array<string, list<PublicSession>>
     */
    private function sessions(array $activityIds): array
    {
        if ($activityIds === []) {
            return [];
        }
        $rows = $this->connection()->table('app.activity_sessions as s')
            ->whereIn('s.activity_id', $activityIds)->whereNull('s.cancelled_at')->where('s.session_date', '>=', now()->toDateString())
            ->orderBy('s.session_date')->orderBy('s.start_time')
            ->selectRaw("s.activity_id, s.session_date::text AS day, s.start_time, s.end_time, s.location, s.capacity,
                (SELECT count(*) FROM app.session_bookings b WHERE b.session_id = s.id AND b.status = 'booked') AS booked")
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $id = self::str($r->activity_id ?? null);
            if ($id === null || count($out[$id] ?? []) >= self::MAX_SESSIONS) {
                continue;
            }
            $capacity = is_numeric($r->capacity ?? null) ? (int) $r->capacity : null;
            $booked = is_numeric($r->booked ?? null) ? (int) $r->booked : 0;
            $out[$id][] = [
                'date' => self::str($r->day ?? null) ?? '',
                'start' => self::str($r->start_time ?? null),
                'end' => self::str($r->end_time ?? null),
                'location' => self::str($r->location ?? null),
                'free_seats' => $capacity === null ? null : max(0, $capacity - $booked),
            ];
        }

        return $out;
    }

    private static function storedPoster(stdClass $r): ?StoredFile
    {
        if (! is_string($r->poster_path ?? null) || ! is_string($r->poster_mime ?? null) || ! is_numeric($r->poster_size ?? null) || ! is_string($r->poster_sha256 ?? null)) {
            return null;
        }

        return new StoredFile($r->poster_path, 'locandina', $r->poster_mime, (int) $r->poster_size, $r->poster_sha256);
    }

    /** @return list<int> */
    private static function weekdays(mixed $value): array
    {
        $raw = is_string($value) ? array_filter(explode(',', trim($value, '{}')), static fn (string $d): bool => $d !== '') : [];

        return array_values(array_map(intval(...), $raw));
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function id(string $activityId): string
    {
        if (! Str::isUuid($activityId)) {
            throw new ActivityError('Attività non trovata.');
        }

        return $activityId;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
