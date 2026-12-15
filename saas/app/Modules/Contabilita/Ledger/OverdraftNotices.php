<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\CurrentOperator;

/**
 * Conti finiti sotto zero con le scritture di questa richiesta (decisione del titolare, 1/12/2026: «Solo avviso»). La
 * registrazione riesce sempre; FlashOverdraft mostra l'avviso dopo il salvataggio. Una copia per richiesta (scoped).
 */
final class OverdraftNotices
{
    /** @var array<string, string> nome del conto => saldo, vuoto per chi non può vederlo */
    private array $accounts = [];

    public function __construct(private readonly CurrentOperator $operator) {}

    public function add(string $name, int $balanceCents): void
    {
        // Il saldo solo a chi può vedere fondi e conti. Si decide qui: a fine richiesta l'operatore non c'è più.
        $this->accounts[$name] = ($this->operator->get()?->can(Ability::ViewFunds) ?? false) ? Money::format($balanceCents) : '';
    }

    /** L'avviso, o null se nessun conto è finito sotto zero. Si legge una volta sola. */
    public function take(): ?string
    {
        if ($this->accounts === []) {
            return null;
        }
        $parts = [];
        foreach ($this->accounts as $name => $balance) {
            $parts[] = '«'.$name.'»'.($balance === '' ? '' : ' ('.$balance.')');
        }
        $this->accounts = [];

        return (count($parts) === 1 ? 'Il conto '.$parts[0].' è sotto zero' : 'I conti '.implode(', ', $parts).' sono sotto zero')
            .': controlla se manca un incasso.';
    }
}
