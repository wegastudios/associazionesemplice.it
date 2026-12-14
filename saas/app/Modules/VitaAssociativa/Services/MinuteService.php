<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Rules\MinuteSignRules;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Libro dei verbali: assemblee dei soci e riunioni del consiglio direttivo, con numerazione progressiva per tipo e
 * anno (dal plugin, Minutes). Il numero (1/2026, 2/2026…) si assegna una volta sola, alla creazione, sotto blocco, e
 * non cambia né si riassegna: nemmeno dopo una cancellazione né se la data passa a un altro anno. L'anno del numero è
 * l'anno fiscale della data della riunione. Un verbale con la data in un esercizio chiuso non si crea, non si
 * modifica e non si cancella.
 *
 * @phpstan-type MinuteRow array{id: string, kind: string, kind_label: string, number: string, meeting_date: string, place: string, title: string, attendees: string, agenda: string, body: string, approved_on: string|null, signed_kind: string, signed_label: string, signed_name: string, signed_sha256: string, signed_info: string, signed_at: string, year_closed: bool}
 */
final readonly class MinuteService
{
    public const MAX_BODY = 60000;

    public const KINDS = ['assembly' => 'Assemblea dei soci', 'board' => 'Consiglio direttivo'];

    public function __construct(private OrgContext $context, private DatabaseManager $db, private YearLock $lock, private AuditLog $audit, private EncryptedFiles $files) {}

    /**
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function save(?string $id, array $in, ?string $userId = null): Minute
    {
        $d = $this->clean($in);
        if ($id !== null) {
            $old = Minute::query()->whereNull('deleted_at')->find($id);
            if ($old === null) {
                throw new InvalidArgumentException('Verbale non trovato.');
            }
            $this->lock->assertOpen($old->meeting_date->format('Y-m-d')); // un verbale di un anno chiuso è immutabile
            $this->lock->assertOpen($d['meeting_date']); // e non si sposta dentro un anno chiuso
            $old->update($d); // il numero non cambia mai
            $this->audit->record('minutes.updated', 'app.minutes', $old->id, ['kind' => $d['kind']]);

            return $old;
        }
        $this->lock->assertOpen($d['meeting_date']);

        return $this->connection()->transaction(function () use ($d, $userId): Minute {
            $year = $this->lock->yearOf($d['meeting_date']);
            // Un solo verbale alla volta prende il numero: il blocco dura fino alla fine della transazione.
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['minutes-number:'.$this->context->require()->id]);
            // Conta anche i verbali cancellati: un numero usato non torna libero.
            $max = Minute::query()->where('kind', $d['kind'])->where('number_year', $year)->max('number_seq');
            $m = Minute::query()->create($d + ['number_year' => $year, 'number_seq' => (is_numeric($max) ? (int) $max : 0) + 1, 'created_by' => $userId]);
            $this->audit->record('minutes.created', 'app.minutes', $m->id, ['kind' => $d['kind']]);

            return $m;
        });
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $old = Minute::query()->whereNull('deleted_at')->find($id);
        if ($old === null) {
            throw new InvalidArgumentException('Verbale non trovato.');
        }
        $this->lock->assertOpen($old->meeting_date->format('Y-m-d'));
        $signed = MinuteSignatureService::stored($old);
        $old->update(['deleted_at' => now(), 'signed_kind' => null, 'signed_path' => null, 'signed_name' => null, 'signed_mime' => null, 'signed_size' => null, 'signed_sha256' => null, 'signed_info' => null, 'signed_at' => null, 'signed_by' => null]);
        $this->audit->record('minutes.deleted', 'app.minutes', $old->id);
        if ($signed !== null) {
            $this->files->delete($this->context->require()->id, $signed); // il verbale tolto non lascia file sul disco
        }
    }

    /**
     * Verbali dal più recente.
     *
     * @return list<MinuteRow>
     */
    public function all(?string $kind = null, ?int $year = null): array
    {
        $q = Minute::query()->whereNull('deleted_at')->orderByDesc('meeting_date')->orderByDesc('created_at');
        if ($kind !== null && isset(self::KINDS[$kind])) {
            $q->where('kind', $kind);
        }
        if ($year !== null) {
            $q->where('number_year', $year);
        }

        return array_values($q->get()->map(fn (Minute $m): array => $this->row($m))->all());
    }

    /** @return list<int> gli anni dei numeri presenti, dal più recente */
    public function years(): array
    {
        $years = [];
        foreach (Minute::query()->whereNull('deleted_at')->distinct()->orderByDesc('number_year')->pluck('number_year') as $y) {
            if (is_numeric($y)) {
                $years[] = (int) $y;
            }
        }

        return $years;
    }

    /** @return MinuteRow */
    public function row(Minute $m): array
    {
        return [
            'id' => $m->id, 'kind' => $m->kind, 'kind_label' => self::KINDS[$m->kind] ?? $m->kind, 'number' => $m->number(),
            'meeting_date' => $m->meeting_date->format('Y-m-d'), 'place' => (string) $m->place, 'title' => $m->title,
            'attendees' => (string) $m->attendees, 'agenda' => (string) $m->agenda, 'body' => $m->body,
            'approved_on' => $m->approved_on?->format('Y-m-d'),
            'signed_kind' => (string) $m->signed_kind, 'signed_label' => MinuteSignRules::label($m->signed_kind), 'signed_name' => (string) $m->signed_name,
            'signed_sha256' => (string) $m->signed_sha256, 'signed_info' => (string) $m->signed_info,
            'signed_at' => $m->signed_at?->setTimezone('Europe/Rome')->format('d/m/Y H:i') ?? '',
            'year_closed' => $this->lock->isClosed($m->meeting_date->format('Y-m-d')),
        ];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{kind: string, meeting_date: string, place: string, title: string, attendees: string, agenda: string, body: string, approved_on: string|null}
     *
     * @throws InvalidArgumentException
     */
    private function clean(array $in): array
    {
        $kind = self::text($in, 'kind');
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Scegli il tipo di riunione.');
        }
        $date = self::date(self::text($in, 'meeting_date'));
        if ($date === null) {
            throw new InvalidArgumentException('Indica la data della riunione.');
        }
        $title = mb_substr(self::text($in, 'title'), 0, 190);
        if ($title === '') {
            throw new InvalidArgumentException('Indica un titolo (ad esempio «Approvazione del rendiconto»).');
        }
        $body = self::text($in, 'body');
        if ($body === '') {
            throw new InvalidArgumentException('Scrivi il testo del verbale.');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            throw new InvalidArgumentException('Il testo è troppo lungo.');
        }
        $approved = self::text($in, 'approved_on');
        if ($approved !== '' && self::date($approved) === null) {
            throw new InvalidArgumentException('Data di approvazione non valida.');
        }

        return [
            'kind' => $kind, 'meeting_date' => $date, 'place' => mb_substr(self::text($in, 'place'), 0, 190), 'title' => $title,
            'attendees' => mb_substr(self::text($in, 'attendees'), 0, 5000), 'agenda' => mb_substr(self::text($in, 'agenda'), 0, 5000),
            'body' => $body, 'approved_on' => $approved === '' ? null : $approved,
        ];
    }

    /** @param  array<string, mixed>  $in */
    private static function text(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return is_string($v) ? trim($v) : '';
    }

    private static function date(string $v): ?string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $dt !== false && $dt->format('Y-m-d') === $v ? $v : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
