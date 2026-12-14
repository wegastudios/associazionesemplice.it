<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Pagamento con bonifico (dal plugin): gli IBAN dell'associazione da mostrare ai soci, mandare per email e, se si vuole,
 * aggiungere ai promemoria della tessera. Spento di default. Le modifiche passano solo dalla pagina «Pagamenti online».
 */
final readonly class BankTransfer
{
    public const ENABLED = 'payments.bank_enabled';

    public const ACCOUNTS = 'payments.bank_accounts';

    public const TITLE = 'payments.bank_title';

    public const NOTE = 'payments.bank_note';

    public const IN_REMINDERS = 'payments.bank_in_reminders';

    public const MAX_ACCOUNTS = 5;

    public const DEFAULT_TITLE = 'Pagamento con bonifico';

    public const DEFAULT_NOTE = 'Indica nella causale il tuo nome e cognome e il motivo del pagamento. Non appena riceviamo il bonifico, registriamo il pagamento.';

    public function __construct(private OrgSettings $settings) {}

    /** Acceso dall'associazione e con almeno un conto valido. */
    public function enabled(): bool
    {
        return $this->settings->get(self::ENABLED) === true && $this->accounts() !== [];
    }

    public function inReminders(): bool
    {
        return $this->enabled() && $this->settings->get(self::IN_REMINDERS) === true;
    }

    public function title(): string
    {
        return $this->text(self::TITLE) ?? self::DEFAULT_TITLE;
    }

    public function note(): string
    {
        return $this->text(self::NOTE) ?? self::DEFAULT_NOTE;
    }

    /** @return list<array{label: string, holder: string, iban: string, bic: string, bank: string, note: string}> */
    public function accounts(): array
    {
        $raw = $this->settings->get(self::ACCOUNTS);
        $rows = is_string($raw) ? json_decode($raw, true) : null;

        return self::clean(is_array($rows) ? $rows : []);
    }

    /**
     * Solo gli IBAN validi, campi accorciati, al massimo MAX_ACCOUNTS.
     *
     * @param  array<mixed>  $rows
     * @return list<array{label: string, holder: string, iban: string, bic: string, bank: string, note: string}>
     */
    public static function clean(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $text = static fn (string $k, int $max): string => mb_substr(trim(strip_tags(is_string($row[$k] ?? null) ? $row[$k] : '')), 0, $max);
            $iban = is_string($row['iban'] ?? null) ? $row['iban'] : '';
            if (count($out) >= self::MAX_ACCOUNTS || ! Iban::isValid($iban)) {
                continue;
            }
            $out[] = [
                'label' => $text('label', 60), 'holder' => $text('holder', 120), 'iban' => Iban::normalize($iban),
                'bic' => mb_substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($text('bic', 20))), 0, 11),
                'bank' => $text('bank', 80), 'note' => $text('note', 200),
            ];
        }

        return $out;
    }

    /**
     * Causale suggerita (al massimo 140 caratteri, come nei bonifici SEPA): «Rossi Mario - Quota associativa 2026».
     *
     * @param  list<string>  $labels
     */
    public static function reason(string $lastName, string $firstName, array $labels = []): string
    {
        $who = trim($lastName.' '.$firstName);
        $labels = array_values(array_filter($labels));

        return mb_substr($who.($labels === [] ? '' : ' - '.implode(', ', $labels)), 0, 140);
    }

    /**
     * Le coordinate riga per riga, per le email.
     *
     * @return list<string>
     */
    public function lines(?string $reason = null): array
    {
        $lines = [$this->title().':'];
        foreach ($this->accounts() as $a) {
            foreach ([$a['label'], $a['holder'] === '' ? '' : 'Intestato a: '.$a['holder'], 'IBAN: '.Iban::format($a['iban']),
                $a['bic'] === '' ? '' : 'BIC/SWIFT: '.$a['bic'], $a['bank'] === '' ? '' : 'Banca: '.$a['bank'], $a['note']] as $line) {
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        if ($reason !== null) {
            $lines[] = 'Causale: '.$reason;
        }
        $lines[] = $this->note();

        return $lines;
    }

    private function text(string $key): ?string
    {
        $v = $this->settings->get($key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
