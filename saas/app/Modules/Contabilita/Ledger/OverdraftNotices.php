<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Contabilita\Contracts\Money;

/**
 * Conti finiti sotto zero con le scritture di questa richiesta (decisione del titolare, 1/12/2026: «Solo avviso»). La
 * registrazione riesce sempre; FlashOverdraft mostra l'avviso dopo il salvataggio. Una copia per richiesta (scoped).
 */
final class OverdraftNotices
{
    /** @var array<string, string> nome del conto => saldo */
    private array $accounts = [];

    public function add(string $name, int $balanceCents): void
    {
        $this->accounts[$name] = Money::format($balanceCents);
    }

    /** L'avviso, o null se nessun conto è finito sotto zero. Si legge una volta sola. Il saldo solo a chi può vedere fondi e conti. */
    public function take(bool $withBalance = true): ?string
    {
        if ($this->accounts === []) {
            return null;
        }
        $parts = [];
        foreach ($this->accounts as $name => $balance) {
            $parts[] = '«'.$name.'»'.($withBalance ? ' ('.$balance.')' : '');
        }
        $this->accounts = [];

        return (count($parts) === 1 ? 'Il conto '.$parts[0].' è sotto zero' : 'I conti '.implode(', ', $parts).' sono sotto zero')
            .': controlla se manca un incasso.';
    }
}
