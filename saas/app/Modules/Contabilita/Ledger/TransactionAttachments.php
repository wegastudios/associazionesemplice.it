<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\DecryptionFailed;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Contabilita\Contracts\AttachmentsAdded;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\TxType;
use App\Modules\Contabilita\Models\TransactionAttachment;
use App\Modules\Contabilita\Rules\AttachmentRules;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use Closure;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Allegati dei movimenti di prima nota (dal plugin, Attachments, passo E9a): scontrini e fatture in PDF o foto, più file per
 * movimento. I file si controllano tutti PRIMA di registrare qualsiasi cosa (tipo reale, dimensione, doppioni, quanti), si
 * salvano cifrati come i certificati medici e si leggono solo da download(), che lascia una riga nel registro delle azioni.
 * Non si allega a un movimento annullato, a un giroconto o in un anno fiscale chiuso; nell'anno chiuso non si toglie nemmeno.
 * Togliere un allegato cancella il file cifrato e lascia la riga (removed_at) come traccia. Dopo ogni aggiunta parte
 * l'evento AttachmentsAdded, dentro la stessa transazione.
 *
 * @phpstan-type Checked array{file: UploadedFile, name: string, mime: string, size: int, sha256: string}
 * @phpstan-type Item array{id: string, name: string, size: string, date: string}
 */
final readonly class TransactionAttachments
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
        private EncryptedFiles $files,
        private StorageQuota $quota,
        private Features $features,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::LedgerAttachments);
    }

    /**
     * Aggiunge i file a un movimento già registrato.
     *
     * @param  list<UploadedFile>  $files
     * @return int quanti allegati sono stati aggiunti
     */
    public function add(string $transactionId, array $files): int
    {
        if (! Str::isUuid($transactionId)) {
            throw new LedgerError('Movimento non trovato o annullato.');
        }
        if ($files === []) {
            throw new LedgerError('Scegli almeno un file da allegare.');
        }

        return count($this->record(static fn (): string => $transactionId, $files)['attachments']);
    }

    /**
     * Registra un movimento ($record, che ne restituisce l'id: per esempio la nuova spesa) e gli allega i file, tutto o niente:
     * i file si controllano prima di registrare, e se un passaggio fallisce non resta né il movimento né un file sul disco.
     *
     * @param  Closure(): string  $record
     * @param  list<UploadedFile>  $files
     * @return array{transaction: string, attachments: list<string>}
     */
    public function record(Closure $record, array $files): array
    {
        $checked = $this->check($files);
        if ($checked === []) {
            $id = $record();

            return ['transaction' => $id, 'attachments' => []];
        }
        $orgId = $this->context->require()->id;
        try {
            $this->quota->assertRoom($orgId, (int) array_sum(array_column($checked, 'size')));
        } catch (StorageFull) {
            throw new LedgerError('Lo spazio del piano è esaurito: gli allegati non sono stati salvati.');
        }

        /** @var list<StoredFile> $stored */
        $stored = [];
        try {
            foreach ($checked as $c) {
                $stored[] = $this->files->store($orgId, (string) $c['file']->getRealPath(), $c['name'], $c['mime']);
            }

            return $this->connection()->transaction(function () use ($record, $checked, $stored): array {
                $txId = $record();
                $this->assertCanAttach($txId, $checked);
                $ids = [];
                foreach ($stored as $i => $s) {
                    $a = new TransactionAttachment([
                        'transaction_id' => $txId, 'file_path' => $s->path, 'file_name' => $checked[$i]['name'], 'file_mime' => $s->mime,
                        'file_size' => $s->size, 'file_sha256' => $s->sha256, 'created_by' => $this->userId(),
                    ]);
                    $a->save();
                    $ids[] = $a->id;
                    $this->audit->record('ledger.attachment_added', 'app.transactions', $txId, ['attachment' => $a->id, 'bytes' => $s->size, 'type' => $s->mime]);
                }
                // Nella stessa transazione: chi ascolta (l'attribuzione delle spese ai fondi, passo E9b) è tutto o niente con l'aggiunta.
                Event::dispatch(new AttachmentsAdded($txId, $ids));

                return ['transaction' => $txId, 'attachments' => $ids];
            });
        } catch (Throwable $e) {
            foreach ($stored as $s) {
                $this->files->delete($orgId, $s);
            }
            throw $e;
        }
    }

    /**
     * Controlla i file caricati prima di registrare qualsiasi cosa: arrivati bene, non vuoti, non oltre i 10 MB, PDF o foto
     * (dal contenuto, con l'estensione giusta), senza doppioni tra loro, al massimo 10.
     *
     * @param  list<UploadedFile>  $files
     * @return list<Checked>
     */
    public function check(array $files): array
    {
        $out = [];
        $seen = [];
        foreach ($files as $file) {
            $original = $file->getClientOriginalName();
            if (! $file->isValid()) {
                throw new LedgerError(AttachmentRules::uploadError($original, $file->getError()));
            }
            $path = (string) $file->getRealPath();
            if ($path === '' || ! is_readable($path)) {
                throw new LedgerError(AttachmentRules::uploadError($original, UPLOAD_ERR_NO_FILE));
            }
            $size = (int) $file->getSize();
            $mime = (string) $file->getMimeType();
            $error = AttachmentRules::check($original, $size, $mime);
            if ($error !== null) {
                throw new LedgerError($error);
            }
            $hash = (string) hash_file('sha256', $path);
            if (isset($seen[$hash])) {
                throw new LedgerError(AttachmentRules::duplicate($original));
            }
            $seen[$hash] = true;
            $out[] = ['file' => $file, 'name' => AttachmentRules::displayName($original), 'mime' => $mime, 'size' => $size, 'sha256' => $hash];
        }
        if (count($out) > AttachmentRules::MAX_PER_TX) {
            throw new LedgerError(AttachmentRules::tooMany());
        }

        return $out;
    }

    /**
     * Sotto il blocco del movimento: esiste, non è annullato né un giroconto, il suo anno fiscale è aperto, non ha già gli
     * stessi file e con questi non supera il numero massimo.
     *
     * @param  list<Checked>  $checked
     */
    private function assertCanAttach(string $txId, array $checked): void
    {
        $tx = $this->lockTransaction($txId);
        if ($tx === null || $tx['voided']) {
            throw new LedgerError('Movimento non trovato o annullato.');
        }
        if ($tx['type'] === TxType::TransferIn->value || $tx['type'] === TxType::TransferOut->value) {
            throw new LedgerError('Ai giroconti non si allegano file.');
        }
        $this->assertYearOpen($tx['year']);
        $existing = $this->connection()->table('app.transaction_attachments')->where('transaction_id', $txId)->whereNull('removed_at')->pluck('file_sha256')->all();
        foreach ($checked as $c) {
            if (in_array($c['sha256'], $existing, true)) {
                throw new LedgerError(AttachmentRules::duplicate($c['name']));
            }
        }
        if (count($existing) + count($checked) > AttachmentRules::MAX_PER_TX) {
            throw new LedgerError(AttachmentRules::tooMany());
        }
    }

    /**
     * Toglie un allegato dall'elenco: il file cifrato si cancella, la riga resta con chi e quando. Nell'anno fiscale chiuso no.
     *
     * @return string l'id del movimento
     */
    public function remove(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new LedgerError('Allegato non trovato.');
        }
        [$txId, $file] = $this->connection()->transaction(function () use ($id): array {
            $a = TransactionAttachment::query()->whereKey($id)->lockForUpdate()->first();
            if ($a === null || $a->removed_at !== null || $a->file_path === null) {
                throw new LedgerError('Allegato non trovato.');
            }
            $tx = $this->lockTransaction($a->transaction_id);
            if ($tx !== null) {
                $this->assertYearOpen($tx['year']);
            }
            $file = self::stored($a, $a->file_path);
            $this->connection()->table('app.transaction_attachments')->where('id', $a->id)
                ->update(['file_path' => null, 'removed_at' => now(), 'removed_by' => $this->userId()]);
            $this->audit->record('ledger.attachment_removed', 'app.transactions', $a->transaction_id, ['attachment' => $a->id]);

            return [$a->transaction_id, $file];
        });
        // Dopo la transazione: se il disco non risponde, la riga resta comunque tolta e il file lo ritrova il riconteggio notturno.
        $this->files->delete($this->context->require()->id, $file);

        return $txId;
    }

    public function download(string $id): StreamedResponse
    {
        $a = Str::isUuid($id) ? TransactionAttachment::query()->find($id) : null;
        if ($a === null || $a->removed_at !== null || $a->file_path === null) {
            throw new LedgerError('Allegato non trovato.');
        }
        $this->audit->record('ledger.attachment_read', 'app.transactions', $a->transaction_id, ['attachment' => $a->id]);

        return $this->files->download($this->context->require()->id, self::stored($a, $a->file_path));
    }

    /**
     * Il contenuto in chiaro di un allegato attivo per la copia di sicurezza (con la riga nel registro), o null se il file
     * manca o non si decifra.
     */
    public function readForBackup(TransactionAttachment $a): ?string
    {
        if ($a->file_path === null) {
            return null;
        }
        try {
            $plain = $this->files->read($this->context->require()->id, self::stored($a, $a->file_path));
        } catch (UnableToReadFile|DecryptionFailed) {
            return null;
        }
        $this->audit->record('ledger.attachment_read', 'app.transactions', $a->transaction_id, ['attachment' => $a->id, 'via' => 'copia di sicurezza']);

        return $plain;
    }

    /**
     * Gli allegati attivi dei movimenti indicati, in ordine di caricamento.
     *
     * @param  list<string>  $transactionIds
     * @return array<string, list<Item>> movimento => allegati
     */
    public function forTransactions(array $transactionIds): array
    {
        $ids = array_values(array_filter($transactionIds, static fn (string $id): bool => Str::isUuid($id)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (TransactionAttachment::query()->whereIn('transaction_id', $ids)->whereNull('removed_at')->orderBy('created_at')->orderBy('id')->get() as $a) {
            $out[$a->transaction_id][] = [
                'id' => $a->id, 'name' => AttachmentRules::displayName($a->file_name), 'size' => AttachmentRules::formatSize($a->file_size),
                'date' => $a->created_at?->setTimezone('Europe/Rome')->format('d/m/Y') ?? '',
            ];
        }

        return $out;
    }

    /**
     * Tutti gli allegati (anche quelli tolti, senza più il file) con il loro movimento, per l'esportazione completa; con $year
     * solo gli attivi dei movimenti di quell'anno fiscale, per i documenti leggibili. Anche a interruttore spento.
     *
     * @return list<array{attachment: TransactionAttachment, date: string, description: string, cents: int}>
     */
    public function exportRows(?int $year = null): array
    {
        $q = TransactionAttachment::query()->orderBy('created_at')->orderBy('id');
        if ($year !== null) {
            $q->whereNull('removed_at')->whereIn('transaction_id', $this->connection()->table('app.transactions')->where('fiscal_year', $year)->select('id'));
        }
        $attachments = $q->get();
        if ($attachments->isEmpty()) {
            return [];
        }
        $txs = [];
        foreach ($this->connection()->table('app.transactions as t')->leftJoin('app.categories as c', 'c.id', '=', 't.category_id')
            ->whereIn('t.id', $attachments->pluck('transaction_id')->unique()->values()->all())
            ->get(['t.id', 't.tx_date', 't.type', 't.amount_cents', 't.description', 'c.name']) as $t) {
            $v = get_object_vars($t);
            $s = static fn (string $k): string => is_scalar($v[$k] ?? null) ? (string) $v[$k] : '';
            $sign = TxType::tryFrom($s('type'))?->sign() ?? 1;
            $txs[$s('id')] = ['date' => substr($s('tx_date'), 0, 10), 'description' => $s('description') !== '' ? $s('description') : $s('name'), 'cents' => $sign * (int) $s('amount_cents')];
        }
        $out = [];
        foreach ($attachments as $a) {
            $tx = $txs[$a->transaction_id] ?? ['date' => '', 'description' => '', 'cents' => 0];
            $out[] = ['attachment' => $a] + $tx;
        }

        return $out;
    }

    /** Ci sono allegati (anche tolti)? */
    public function any(): bool
    {
        return $this->connection()->table('app.transaction_attachments')->exists();
    }

    /** Quanti allegati attivi metterebbe nei documenti leggibili (tutti gli anni o uno). */
    public function activeCount(?int $year = null): int
    {
        $q = $this->connection()->table('app.transaction_attachments')->whereNull('removed_at');
        if ($year !== null) {
            $q->whereIn('transaction_id', $this->connection()->table('app.transactions')->where('fiscal_year', $year)->select('id'));
        }

        return $q->count();
    }

    /** @return array{year: int, type: string, voided: bool}|null */
    private function lockTransaction(string $txId): ?array
    {
        $tx = $this->connection()->table('app.transactions')->where('id', $txId)->lockForUpdate()->first(['fiscal_year', 'type', 'voided_at']);
        if ($tx === null) {
            return null;
        }
        $v = get_object_vars($tx);

        return ['year' => is_numeric($v['fiscal_year'] ?? null) ? (int) $v['fiscal_year'] : 0, 'type' => is_string($v['type'] ?? null) ? $v['type'] : '', 'voided' => ($v['voided_at'] ?? null) !== null];
    }

    /** L'anno fiscale è aperto, sotto blocco condiviso: la chiusura aspetta che l'operazione finisca. */
    private function assertYearOpen(int $year): void
    {
        $status = $this->connection()->table('app.fiscal_years')->where('year', $year)->sharedLock()->value('status');
        if ($status === 'closed') {
            throw new LedgerError('L\'anno fiscale '.$year.' è chiuso: per modificarlo va riaperto.');
        }
    }

    private static function stored(TransactionAttachment $a, string $path): StoredFile
    {
        return new StoredFile($path, AttachmentRules::displayName($a->file_name), $a->file_mime, $a->file_size, $a->file_sha256);
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) ? $id : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
