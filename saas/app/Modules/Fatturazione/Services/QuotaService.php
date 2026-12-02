<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Fatturazione\Contracts\EInvoiceUsage;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEntry;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;

/**
 * Quota di fatture dell'anno solare: quelle comprese nel pacchetto (diritti del portale, `yearly`) più le ricariche
 * dell'anno, meno le fatture inviate. Le ricariche scadono a fine anno solare (decisione del titolare, 2/12/2026).
 * Una fattura scartata dallo SDI non conta. Oltre la quota si blocca solo l'emissione, mai la ricezione.
 * I metodi che non portano l'associazione lavorano su quella corrente.
 */
final class QuotaService implements EInvoiceUsage
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly OrgContext $context,
    ) {}

    /** Fatture comprese nel pacchetto per un anno (0 senza pacchetto). */
    public function included(string $orgId): int
    {
        $limit = $this->entitlements->for($orgId)->limit(Package::EInvoice, 'yearly');

        return is_int($limit) && $limit > 0 ? $limit : 0;
    }

    public function topups(int $year): int
    {
        return (int) EInvoiceEntry::query()->where('year', $year)->where('kind', 'topup')->sum('delta');
    }

    public function used(int $year): int
    {
        $valid = EInvoice::query()->select('id')->where('status', '<>', 'rejected');

        return EInvoiceEntry::query()->where('year', $year)->where('kind', 'sent')->whereIn('einvoice_id', $valid)->count();
    }

    /** Fatture ancora inviabili nell'anno, per l'associazione corrente. */
    public function remaining(int $year): int
    {
        $orgId = $this->context->require()->id;

        return max(0, $this->included($orgId) + $this->topups($year) - $this->used($year));
    }

    /** @throws QuotaExceeded */
    public function assertCanSend(int $year): void
    {
        if ($this->remaining($year) < 1) {
            $included = $this->included($this->context->require()->id);

            throw new QuotaExceeded(
                $included > 0
                    ? "Hai usato tutte le fatture elettroniche comprese quest'anno ({$included}). Per inviarne altre acquista una ricarica: vale fino al 31 dicembre."
                    : 'Il pacchetto Fattura elettronica non è attivo: per inviare fatture serve acquistarlo.',
            );
        }
    }

    /** Segna una fattura come inviata: consuma una unità della quota dell'anno in cui parte (una sola volta per fattura). */
    public function recordSent(EInvoice $invoice, ?int $year = null): void
    {
        $exists = EInvoiceEntry::query()->where('kind', 'sent')->where('einvoice_id', $invoice->id)->exists();
        if ($exists) {
            return;
        }
        EInvoiceEntry::create(['year' => $year ?? $invoice->year, 'kind' => 'sent', 'delta' => -1, 'einvoice_id' => $invoice->id]);
    }

    public function addTopup(int $year, int $count): void
    {
        EInvoiceEntry::create(['year' => $year, 'kind' => 'topup', 'delta' => $count]);
    }

    public function sentThisYear(string $orgId): int
    {
        $year = (int) now()->format('Y');

        return $this->context->run($orgId, fn (): int => $this->used($year));
    }
}
