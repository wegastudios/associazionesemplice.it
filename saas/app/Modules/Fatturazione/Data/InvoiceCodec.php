<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Data;

/** Fotografia di una fattura come array (colonna `invoice` in JSON) e ritorno. Importi in centesimi, come nei dati. */
final class InvoiceCodec
{
    /** @return array<string, mixed> */
    public static function toArray(Invoice $i): array
    {
        return [
            'type' => $i->type,
            'number' => $i->number,
            'date' => $i->date,
            'seller' => self::party($i->seller),
            'seller_regime' => $i->sellerRegime,
            'buyer' => self::party($i->buyer),
            'recipient_code' => $i->recipientCode,
            'recipient_pec' => $i->recipientPec,
            'lines' => array_map(static fn (InvoiceLine $l): array => [
                'description' => $l->description, 'quantity_milli' => $l->quantityMilli, 'unit_price_cents' => $l->unitPriceCents,
                'vat_rate' => $l->vatRate, 'nature' => $l->nature, 'legal_reference' => $l->legalReference, 'unit' => $l->unit,
            ], $i->lines),
            'stamp_duty' => $i->stampDuty,
            'payment' => $i->payment === null ? null : ['mode' => $i->payment->mode, 'iban' => $i->payment->iban, 'due_date' => $i->payment->dueDate],
            'notes' => $i->notes,
            'related_number' => $i->relatedNumber,
            'related_date' => $i->relatedDate,
        ];
    }

    /** @param  array<string, mixed>  $a */
    public static function fromArray(array $a): Invoice
    {
        $lines = [];
        foreach (self::arrays($a['lines'] ?? null) as $l) {
            $lines[] = new InvoiceLine(
                self::str($l, 'description'), self::int($l, 'quantity_milli'), self::int($l, 'unit_price_cents'), self::int($l, 'vat_rate'),
                self::nstr($l, 'nature'), self::nstr($l, 'legal_reference'), self::nstr($l, 'unit'),
            );
        }
        $p = $a['payment'] ?? null;
        $payment = is_array($p) ? new Payment(self::str($p, 'mode'), self::nstr($p, 'iban'), self::nstr($p, 'due_date')) : null;
        $notes = [];
        foreach (is_array($a['notes'] ?? null) ? $a['notes'] : [] as $n) {
            $notes[] = is_string($n) ? $n : '';
        }

        return new Invoice(
            type: self::str($a, 'type'),
            number: self::str($a, 'number'),
            date: self::str($a, 'date'),
            seller: self::partyFrom($a['seller'] ?? null),
            sellerRegime: self::str($a, 'seller_regime'),
            buyer: self::partyFrom($a['buyer'] ?? null),
            recipientCode: self::str($a, 'recipient_code'),
            recipientPec: self::nstr($a, 'recipient_pec'),
            lines: $lines,
            stampDuty: ($a['stamp_duty'] ?? false) === true,
            payment: $payment,
            notes: $notes,
            relatedNumber: self::nstr($a, 'related_number'),
            relatedDate: self::nstr($a, 'related_date'),
        );
    }

    /** @return array<string, mixed> */
    private static function party(Party $p): array
    {
        return [
            'name' => $p->name, 'first_name' => $p->firstName, 'last_name' => $p->lastName, 'vat_id' => $p->vatId,
            'fiscal_code' => $p->fiscalCode, 'street' => $p->street, 'street_number' => $p->streetNumber, 'zip' => $p->zip,
            'city' => $p->city, 'province' => $p->province, 'country' => $p->country,
        ];
    }

    private static function partyFrom(mixed $a): Party
    {
        $a = is_array($a) ? $a : [];

        return new Party(
            self::nstr($a, 'name'), self::nstr($a, 'first_name'), self::nstr($a, 'last_name'), self::nstr($a, 'vat_id'),
            self::nstr($a, 'fiscal_code'), self::str($a, 'street'), self::nstr($a, 'street_number'), self::str($a, 'zip'),
            self::str($a, 'city'), self::nstr($a, 'province'), self::str($a, 'country') === '' ? 'IT' : self::str($a, 'country'),
        );
    }

    /** @return list<array<mixed>> */
    private static function arrays(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @param  array<mixed>  $a */
    private static function str(array $a, string $k): string
    {
        $v = $a[$k] ?? '';

        return is_string($v) ? $v : '';
    }

    /** @param  array<mixed>  $a */
    private static function nstr(array $a, string $k): ?string
    {
        $v = $a[$k] ?? null;

        return is_string($v) ? $v : null;
    }

    /** @param  array<mixed>  $a */
    private static function int(array $a, string $k): int
    {
        $v = $a[$k] ?? 0;

        return is_int($v) ? $v : 0;
    }
}
