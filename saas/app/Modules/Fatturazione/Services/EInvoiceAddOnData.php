<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * I dati della fattura elettronica per quando il pacchetto viene tolto (decisione di Luca, 4/12/2026: gli adempimenti legali
 * sono dell'associazione; l'esportazione completa resta sempre disponibile e gli avvisi la indicano).
 * Dopo 12 mesi: le bozze si cancellano sempre; fatture emesse, ricevute, passaggi e ricevute dello SDI si cancellano, tranne
 * se l'ente ha ANCORA l'Archivio di legge (rinnovato): lì si cancella solo ciò che ha più di 10 anni (data della fattura).
 * Archivio non rinnovato = si cancella tutto dopo 12 mesi come gli altri add-on (decisione di Luca del 9/12/2026: la
 * conservazione di legge è dell'ente). La prima nota non si tocca mai.
 * Le impronte del registro restano (solo codici, nessun contenuto).
 */
final readonly class EInvoiceAddOnData implements AddOnData
{
    public const ARCHIVE_YEARS = 10;

    public function __construct(private DatabaseManager $db, private OrgContext $context, private Entitlements $entitlements) {}

    public function feature(): Feature
    {
        return Feature::EInvoice;
    }

    public function count(): int
    {
        return EInvoice::query()->count() + EInvoiceInbox::query()->count();
    }

    public function purge(): int
    {
        $org = $this->context->require();
        $cutoff = $this->entitlements->for($org->id)->has(Package::EInvoiceArchive)
            ? CarbonImmutable::today()->subYears(self::ARCHIVE_YEARS)->toDateString()
            : null;
        $connection = $this->db->connection($org->connection);

        // Fatture emesse: bozze sempre; il resto solo se non c'è l'Archivio o se più vecchio di 10 anni.
        /** @var list<string> $ids */
        $ids = EInvoice::query()
            ->where(static function ($q) use ($cutoff): void {
                $q->whereNull('seq');
                if ($cutoff === null) {
                    $q->orWhereNotNull('seq');
                } else {
                    $q->orWhere('issue_date', '<', $cutoff);
                }
            })->get()->map(static fn (EInvoice $i): string => $i->id)->all();
        $total = 0;
        // Una nota di credito si toglie prima della fattura a cui rimanda; una fattura ancora richiamata da una che resta, resta.
        for ($pass = 0; $pass < 20 && $ids !== []; $pass++) {
            /** @var list<string> $blocked */
            $blocked = EInvoice::query()->whereIn('related_id', $ids)->get()->map(static fn (EInvoice $i): string => (string) $i->related_id)->all();
            $free = array_values(array_diff($ids, $blocked));
            if ($free === []) {
                break;
            }
            $connection->table('app.einvoice_events')->whereIn('einvoice_id', $free)->delete();
            $connection->table('app.einvoice_entries')->whereIn('einvoice_id', $free)->delete();
            $total += EInvoice::query()->whereIn('id', $free)->toBase()->delete();
            $ids = array_values(array_intersect($ids, $blocked));
        }

        $inbox = EInvoiceInbox::query();
        if ($cutoff !== null) {
            $inbox->whereRaw('COALESCE(issue_date, created_at::date) < ?', [$cutoff]);
        }

        return $total + $inbox->toBase()->delete();
    }
}
