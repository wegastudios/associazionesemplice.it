<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Fatturazione\Contracts\EInvoiceUsage;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEntry;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quota di fatture. Prima le fatture comprese nel pacchetto per l'anno solare (diritti del portale, `yearly`), poi le
 * ricariche, dalla più vecchia. Ogni ricarica scade 12 mesi dopo l'acquisto; se il pacchetto viene tolto, le ricariche
 * restanti non si usano più (decisione dei consulenti, 2/12/2026). Una fattura scartata dallo SDI non conta.
 * Oltre la quota si blocca solo l'emissione, mai la ricezione. Lavora sull'associazione corrente.
 */
final class QuotaService implements EInvoiceUsage
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly OrgContext $context,
    ) {}

    /** Fatture comprese nel pacchetto per ogni anno solare; null se il pacchetto non c'è. */
    public function included(string $orgId): ?int
    {
        $limit = $this->entitlements->for($orgId)->limit(Package::EInvoice, 'yearly');

        return is_int($limit) ? max(0, $limit) : null;
    }

    /** Fatture inviate nell'anno solare (le scartate non contano). */
    public function used(int $year): int
    {
        return EInvoiceEntry::query()->where('year', $year)->where('kind', 'sent')->whereIn('einvoice_id', $this->valid())->count();
    }

    /** Fatture delle ricariche ancora disponibili adesso (non scadute, non consumate). */
    public function topupLeft(): int
    {
        return $this->snapshot((int) now('Europe/Rome')->format('Y'))['topup_left'];
    }

    /** Fatture ancora inviabili adesso. */
    public function remaining(int $year): int
    {
        return $this->snapshot($year)['remaining'];
    }

    /**
     * Rifà il consumo in ordine di tempo: ogni fattura inviata prende prima dalla quota dell'anno in cui è partita, poi
     * dalla ricarica più vecchia valida in quel momento.
     *
     * @return array{included_left: int, topup_left: int, remaining: int, active: bool}
     */
    public function snapshot(int $year): array
    {
        $included = $this->included($this->context->require()->id);
        if ($included === null) {
            return ['included_left' => 0, 'topup_left' => 0, 'remaining' => 0, 'active' => false];
        }
        $topups = [];
        foreach (EInvoiceEntry::query()->where('kind', 'topup')->orderBy('created_at')->orderBy('id')->get() as $t) {
            $topups[] = ['left' => $t->delta, 'from' => $t->created_at, 'until' => $t->expires_at ?? $t->created_at];
        }
        $usedByYear = [];
        $sent = EInvoiceEntry::query()->where('kind', 'sent')->whereIn('einvoice_id', $this->valid())->orderBy('created_at')->orderBy('id')->get();
        foreach ($sent as $s) {
            $usedByYear[$s->year] = ($usedByYear[$s->year] ?? 0) + 1;
            if ($usedByYear[$s->year] <= $included) {
                continue;
            }
            foreach ($topups as $i => $t) {
                if ($t['left'] > 0 && $t['from'] <= $s->created_at && $t['until'] > $s->created_at) {
                    $topups[$i]['left']--;

                    break;
                }
            }
        }
        $now = CarbonImmutable::now();
        $topupLeft = 0;
        foreach ($topups as $t) {
            if ($t['until'] > $now) {
                $topupLeft += $t['left'];
            }
        }
        $includedLeft = max(0, $included - ($usedByYear[$year] ?? 0));

        return ['included_left' => $includedLeft, 'topup_left' => $topupLeft, 'remaining' => $includedLeft + $topupLeft, 'active' => true];
    }

    /** @throws QuotaExceeded */
    public function assertCanSend(int $year): void
    {
        $s = $this->snapshot($year);
        if (! $s['active']) {
            throw new QuotaExceeded('Il pacchetto Fattura elettronica non è attivo: per inviare fatture serve acquistarlo.');
        }
        if ($s['remaining'] < 1) {
            $included = (int) $this->included($this->context->require()->id);

            throw new QuotaExceeded("Hai usato tutte le fatture elettroniche comprese quest'anno ({$included}) e le ricariche. Per inviarne altre acquista una ricarica: vale 12 mesi dall'acquisto.");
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

    /** Registra una ricarica: vale 12 mesi dall'acquisto (di partenza adesso). */
    public function addTopup(int $count, ?CarbonImmutable $purchasedAt = null): void
    {
        $at = $purchasedAt ?? CarbonImmutable::now();
        EInvoiceEntry::create([
            'year' => (int) $at->setTimezone('Europe/Rome')->format('Y'), 'kind' => 'topup', 'delta' => $count,
            'created_at' => $at, 'expires_at' => $at->addMonths(12),
        ]);
    }

    public function sentThisYear(string $orgId): int
    {
        $year = (int) now('Europe/Rome')->format('Y');

        return $this->context->run($orgId, fn (): int => $this->used($year));
    }

    /** @return Builder<EInvoice> */
    private function valid(): Builder
    {
        return EInvoice::query()->select('id')->where('status', '<>', 'rejected');
    }
}
