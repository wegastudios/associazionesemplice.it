<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Payments;

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\PayableDues;
use InvalidArgumentException;

/**
 * La commissione di incasso a carico di chi paga (chiave f:{persona}), solo se il metodo è impostato per ribaltarla. Non è mai una
 * voce dovuta: la aggiunge il pagamento. All'incasso va in prima nota come voce di entrata a sé («Altre entrate»), senza ricevuta
 * (la ricevuta è delle quote, non del supplemento) e senza la commissione del conto sopra.
 */
final readonly class ProcessingFeeDues implements PayableDues
{
    public function __construct(private Ledger $ledger) {}

    public function dues(array $personIds): array
    {
        return [];
    }

    public function owns(string $key): bool
    {
        return str_starts_with($key, 'f:');
    }

    public function notEnrolled(string $key): ?string
    {
        return null;
    }

    public function line(string $key, int $cents, int $discountCents, string $note, string $date): array
    {
        throw new InvalidArgumentException('La commissione di incasso si paga solo online.');
    }

    public function attach(string $key, string $transactionId, string $date): void {}

    public function settle(string $key, int $cents, string $accountId, string $date, string $method, bool $anyway = false): ?string
    {
        if (preg_match('#^f:([0-9a-f-]{36})$#', $key, $m) !== 1 || $cents <= 0) {
            throw new InvalidArgumentException('Voce non valida.');
        }
        $category = $this->ledger->categoryFor(CategoryKind::OtherIncome) ?? throw new InvalidArgumentException('Manca la voce «Altre entrate» in prima nota.');
        $this->ledger->recordIncome(new Income($date, $accountId, [new IncomeLine($category, $cents, 'Commissione di incasso a carico di chi paga')], PaymentMethod::from($method), $m[1], receipt: false, accountFee: false));

        return null;
    }
}
