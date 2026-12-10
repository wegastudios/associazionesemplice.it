<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Retention;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\RetainedDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * I file XML delle fatture a fine conservazione (decisioni del titolare del 9/12/2026): quelli delle fatture emesse e delle
 * ricevute. Si toglie solo il contenuto del file (`xml`), con `file_expired_at` come traccia: la riga con i suoi dati,
 * le ricevute dello SDI, le impronte e la prima nota restano. Le regole (quanto e quando) le applica il motore.
 * L'id di un documento è «emessa:UUID» o «ricevuta:UUID»: i due elenchi sono tabelle diverse.
 */
final readonly class EInvoiceFilesRetention implements DocumentRetention
{
    private const ISSUED = 'emessa:';

    private const RECEIVED = 'ricevuta:';

    public function __construct(private DatabaseManager $db, private OrgContext $context, private AuditLog $audit) {}

    public function label(): string
    {
        return 'file XML delle fatture elettroniche';
    }

    public function documents(): iterable
    {
        $issued = $this->connection()->table('app.einvoices')->whereNotNull('xml')->whereNull('file_expired_at')->orderBy('created_at')
            ->selectRaw('id, issue_date, created_at, octet_length(xml) AS bytes')->get();
        foreach ($issued as $row) {
            yield from $this->document(self::ISSUED, get_object_vars($row), 'issue_date');
        }
        $received = $this->connection()->table('app.einvoice_inbox')->whereNotNull('xml')->whereNull('file_expired_at')->orderBy('created_at')
            ->selectRaw('id, COALESCE(issue_date, created_at::date) AS doc_date, created_at, octet_length(xml) AS bytes')->get();
        foreach ($received as $row) {
            yield from $this->document(self::RECEIVED, get_object_vars($row), 'doc_date');
        }
    }

    public function forget(array $ids): int
    {
        $issued = [];
        $received = [];
        foreach ($ids as $id) {
            if (str_starts_with($id, self::ISSUED)) {
                $issued[] = substr($id, strlen(self::ISSUED));
            } elseif (str_starts_with($id, self::RECEIVED)) {
                $received[] = substr($id, strlen(self::RECEIVED));
            }
        }
        $done = 0;
        foreach (array_chunk($issued, 500) as $chunk) {
            $done += $this->connection()->table('app.einvoices')->whereIn('id', $chunk)->whereNotNull('xml')->whereNull('file_expired_at')
                ->update(['xml' => null, 'file_expired_at' => now()]);
        }
        foreach (array_chunk($received, 500) as $chunk) {
            $done += $this->connection()->table('app.einvoice_inbox')->whereIn('id', $chunk)->whereNotNull('xml')->whereNull('file_expired_at')
                ->update(['xml' => null, 'file_expired_at' => now()]);
        }
        if ($done > 0) {
            $this->audit->record('einvoice.files_expired', 'app.einvoices', null, ['files' => $done]);
        }

        return $done;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<RetainedDocument>
     */
    private function document(string $prefix, array $row, string $dateKey): array
    {
        $id = $row['id'] ?? null;
        $date = $row[$dateKey] ?? null;
        $created = $row['created_at'] ?? null;
        if (! is_string($id) || ! is_string($date) || ! is_string($created)) {
            return [];
        }

        return [new RetainedDocument(
            $prefix.$id,
            CarbonImmutable::parse($date, 'Europe/Rome'),
            CarbonImmutable::parse($created)->setTimezone('Europe/Rome'),
            is_numeric($row['bytes'] ?? null) ? (int) $row['bytes'] : 0,
        )];
    }

    private function connection(): Connection
    {
        $c = $this->db->connection($this->context->require()->connection);
        if (! $c instanceof Connection) {
            throw new LogicException('Connessione al database non valida.');
        }

        return $c;
    }
}
