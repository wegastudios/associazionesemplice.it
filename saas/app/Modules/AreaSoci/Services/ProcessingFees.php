<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\PayableDues;

/**
 * @phpstan-import-type Due from PayableDues
 *
 * Commissione di incasso a carico di chi paga, metodo per metodo (come il plugin). Spenta di partenza: in Italia e nell'Unione
 * europea chiedere un supplemento a chi paga con carta è vietato, e con alcuni bonifici e addebiti (direttiva PSD2, D.Lgs. 11/2010),
 * quindi accenderla è una scelta e una responsabilità dell'associazione. Mai sulle donazioni.
 *
 * Le impostazioni (numeri e spunte, nessun testo libero) stanno nelle impostazioni dell'ente: «payments.fee.{metodo}.fixed»
 * (centesimi), «.pct» (punti base: 150 = 1,50 %) e «.pass» (la spunta).
 */
final readonly class ProcessingFees
{
    /** I metodi su cui si può impostare la commissione. */
    public const PROVIDERS = ['stripe', 'paypal', 'satispay', 'sumup'];

    public const MAX_FIXED = 2000;

    public const MAX_BP = 2500;

    /** Chiave della voce nel pagamento: f:{chi paga}. Non è mai una voce dovuta. */
    public const KEY_PREFIX = 'f:';

    public function __construct(private OrgSettings $settings) {}

    /** @return array{fixed: int, bp: int, pass: bool} */
    public function of(string $provider): array
    {
        $fixed = $this->settings->get('payments.fee.'.$provider.'.fixed');
        $bp = $this->settings->get('payments.fee.'.$provider.'.pct');

        return [
            'fixed' => is_int($fixed) ? max(0, min(self::MAX_FIXED, $fixed)) : 0,
            'bp' => is_int($bp) ? max(0, min(self::MAX_BP, $bp)) : 0,
            'pass' => $this->settings->get('payments.fee.'.$provider.'.pass') === true,
        ];
    }

    public function save(string $provider, int $fixedCents, int $bp, bool $pass): void
    {
        $this->settings->set('payments.fee.'.$provider.'.fixed', max(0, min(self::MAX_FIXED, $fixedCents)));
        $this->settings->set('payments.fee.'.$provider.'.pct', max(0, min(self::MAX_BP, $bp)));
        $this->settings->set('payments.fee.'.$provider.'.pass', $pass);
    }

    /** Questo metodo fa pagare la commissione a chi paga (e ne ha una indicata)? */
    public function passes(string $provider): bool
    {
        $f = $this->of($provider);

        return $f['pass'] && ($f['fixed'] > 0 || $f['bp'] > 0);
    }

    /**
     * Quanto si aggiunge al totale perché, tolta la commissione dell'importo addebitato, resti l'importo dovuto: la percentuale
     * si calcola sul totale pagato, quindi il supplemento è più della commissione calcolata sul solo importo dovuto.
     */
    public static function surcharge(int $baseCents, int $fixedCents, int $bp): int
    {
        if ($baseCents <= 0) {
            return 0;
        }
        $bp = max(0, min(self::MAX_BP, $bp));

        return (int) ceil(($baseCents + max(0, $fixedCents)) * 10000 / (10000 - $bp)) - $baseCents;
    }

    /**
     * Aggiunge la voce «Commissione di incasso» se il metodo la fa pagare a chi paga. Le donazioni non contano: su quelle non si
     * ribalta nulla (un pagamento di sole donazioni resta com'è).
     *
     * @param  list<Due>  $items
     * @return list<Due>
     */
    public function add(array $items, string $provider, string $payerId): array
    {
        if (! $this->passes($provider)) {
            return $items;
        }
        $base = 0;
        foreach ($items as $i) {
            if (($i['donation'] ?? false) !== true) {
                $base += $i['amount_cents'];
            }
        }
        $f = $this->of($provider);
        $fee = self::surcharge($base, $f['fixed'], $f['bp']);
        if ($fee > 0) {
            $items[] = ['key' => self::KEY_PREFIX.$payerId, 'person_id' => $payerId, 'group' => 'Commissione', 'label' => 'Commissione di incasso', 'amount_cents' => $fee];
        }

        return $items;
    }

    /** La frase sotto il pulsante del metodo ('' se non fa pagare la commissione). */
    public function note(string $provider): string
    {
        if (! $this->passes($provider)) {
            return '';
        }
        $f = $this->of($provider);
        $parts = [];
        if ($f['bp'] > 0) {
            $parts[] = rtrim(rtrim(number_format($f['bp'] / 100, 2, ',', ''), '0'), ',').'%';
        }
        if ($f['fixed'] > 0) {
            $parts[] = Money::format($f['fixed']);
        }

        return 'Con questo metodo si aggiunge una commissione di incasso ('.implode(' + ', $parts).') al totale.';
    }

    /** @return array<string, string> metodo => frase, solo dei metodi che la fanno pagare */
    public function notes(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $p) {
            $note = $this->note($p);
            if ($note !== '') {
                $out[$p] = $note;
            }
        }

        return $out;
    }
}
