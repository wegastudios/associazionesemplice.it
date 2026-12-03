<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Models\SiteAiTopup;
use App\Modules\Sito\Models\SiteAiUsage;
use Illuminate\Support\Str;

/**
 * Rigenerazioni con l'AI dell'associazione corrente: 20 al mese (si azzerano ogni mese, non si accumulano), poi le
 * ricariche a pagamento, che durano 12 mesi. Si consuma prima il mensile, poi la ricarica che scade prima.
 * Il consumo è atomico (un solo UPDATE condizionato): due richieste insieme non superano mai il tetto.
 */
final readonly class AiQuota
{
    public const TOPUP_MONTHS = 12;

    /** Tetto tecnico antiabuso al mese con la chiave propria: non si paga mai e non tocca i crediti inclusi. */
    public const BYOK_CAP = 50;

    public function monthly(): int
    {
        $limit = config('saas.site.ai_monthly', 20);

        return is_int($limit) ? max(0, $limit) : 20;
    }

    /** Quante rigenerazioni restano, tra mensili e ricariche valide. */
    public function remaining(): int
    {
        $used = SiteAiUsage::query()->where('month', $this->month())->value('used');
        $topups = (int) SiteAiTopup::query()->where('expires_at', '>', now())->sum('remaining');

        return max(0, $this->monthly() - (is_numeric($used) ? (int) $used : 0)) + $topups;
    }

    /** Toglie una rigenerazione; false se non ne restano. */
    public function consume(): bool
    {
        SiteAiUsage::query()->firstOrCreate(['month' => $this->month()], ['used' => 0]);
        $taken = SiteAiUsage::query()->where('month', $this->month())->where('used', '<', $this->monthly())->increment('used');
        if ($taken === 1) {
            return true;
        }
        $ids = SiteAiTopup::query()->where('remaining', '>', 0)->where('expires_at', '>', now())->orderBy('expires_at')->pluck('id');
        foreach ($ids as $id) {
            if (SiteAiTopup::query()->where('id', $id)->where('remaining', '>', 0)->decrement('remaining') === 1) {
                return true;
            }
        }

        return false;
    }

    /** Toglie una rigenerazione fatta con la chiave propria; false oltre il tetto tecnico del mese. */
    public function consumeByok(): bool
    {
        SiteAiUsage::query()->firstOrCreate(['month' => $this->month()], ['used' => 0]);

        return SiteAiUsage::query()->where('month', $this->month())->where('byok_used', '<', self::BYOK_CAP)->increment('byok_used') === 1;
    }

    /** Aggiunge una ricarica (acquistata): vale 12 mesi. */
    public function topUp(int $credits): SiteAiTopup
    {
        $topup = new SiteAiTopup(['credits' => $credits, 'remaining' => $credits, 'expires_at' => now()->addMonths(self::TOPUP_MONTHS)]);
        $topup->id = Str::uuid7()->toString();
        $topup->save();

        return $topup;
    }

    private function month(): string
    {
        return now()->startOfMonth()->toDateString();
    }
}
