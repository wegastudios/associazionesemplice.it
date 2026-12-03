<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

/**
 * Modelli delle scritture di assestamento della partita doppia (fase F2). DA FAR CONTROLLARE AI CONSULENTI.
 * Fonti: codice civile art. 2424-bis c. 6 (ratei e risconti: quote di proventi e costi comuni a due o più esercizi) e
 * art. 2423-bis c. 1 n. 3 (competenza); OIC 18 (ratei e risconti), OIC 15 (crediti), OIC 19 (debiti); OIC 35 per gli
 * enti del Terzo settore; schemi del D.M. 5/3/2020 (righe D ed E dello stato patrimoniale).
 *
 * Ogni modello ha due righe: un conto fisso dello stato patrimoniale e un conto economico che sceglie l'associazione
 * (un costo o un ricavo). Le scritture di assestamento si stornano da sole il primo giorno dell'anno dopo: così,
 * quando arriva il movimento di cassa, il costo o il ricavo non si conta due volte.
 *
 * @phpstan-type Template array{label: string, hint: string, fixed: string, fixed_side: string, economic: string, reverse: bool}
 */
final class EntryTemplates
{
    public const DEBIT = 'debit';

    public const CREDIT = 'credit';

    public const FREE = 'free';

    /** @var array<string, Template> */
    private const TEMPLATES = [
        'invoice_to_receive' => ['label' => 'Fattura da ricevere', 'hint' => 'Un costo dell\'anno la cui fattura arriva l\'anno dopo.',
            'fixed' => 'SP.DB.7', 'fixed_side' => self::CREDIT, 'economic' => ChartRules::COST, 'reverse' => true],
        'invoice_to_issue' => ['label' => 'Fattura da emettere', 'hint' => 'Un ricavo dell\'anno che si fattura o si incassa l\'anno dopo.',
            'fixed' => 'SP.C.II.1', 'fixed_side' => self::DEBIT, 'economic' => ChartRules::REVENUE, 'reverse' => true],
        'member_receivable' => ['label' => 'Quote dei soci ancora da incassare', 'hint' => 'Quote dell\'anno che i soci pagano l\'anno dopo.',
            'fixed' => 'SP.C.II.2', 'fixed_side' => self::DEBIT, 'economic' => ChartRules::REVENUE, 'reverse' => true],
        'accrued_income' => ['label' => 'Rateo attivo', 'hint' => 'Un ricavo maturato nell\'anno che si incassa l\'anno dopo (per esempio interessi).',
            'fixed' => 'SP.D', 'fixed_side' => self::DEBIT, 'economic' => ChartRules::REVENUE, 'reverse' => true],
        'accrued_expense' => ['label' => 'Rateo passivo', 'hint' => 'Un costo maturato nell\'anno che si paga l\'anno dopo (per esempio un affitto pagato a fine periodo).',
            'fixed' => 'SP.E', 'fixed_side' => self::CREDIT, 'economic' => ChartRules::COST, 'reverse' => true],
        'prepaid_expense' => ['label' => 'Risconto attivo', 'hint' => 'La parte di una spesa pagata nell\'anno che riguarda l\'anno dopo (per esempio un\'assicurazione).',
            'fixed' => 'SP.D', 'fixed_side' => self::DEBIT, 'economic' => ChartRules::COST, 'reverse' => true],
        'deferred_income' => ['label' => 'Risconto passivo', 'hint' => 'La parte di un incasso dell\'anno che riguarda l\'anno dopo (per esempio quote o corsi della stagione dopo).',
            'fixed' => 'SP.E', 'fixed_side' => self::CREDIT, 'economic' => ChartRules::REVENUE, 'reverse' => true],
    ];

    /** @return array<string, Template> */
    public static function all(): array
    {
        return self::TEMPLATES;
    }

    /** @return Template|null */
    public static function get(string $key): ?array
    {
        return self::TEMPLATES[$key] ?? null;
    }

    /**
     * Le due righe del modello: il conto economico sta dall'altra parte del conto fisso.
     *
     * @return list<array{code: string, debit: int, credit: int}>
     */
    public static function lines(string $key, string $economicCode, int $cents): array
    {
        $t = self::TEMPLATES[$key] ?? null;
        if ($t === null) {
            return [];
        }
        $fixedDebit = $t['fixed_side'] === self::DEBIT;

        return [
            ['code' => $fixedDebit ? $t['fixed'] : $economicCode, 'debit' => $cents, 'credit' => 0],
            ['code' => $fixedDebit ? $economicCode : $t['fixed'], 'debit' => 0, 'credit' => $cents],
        ];
    }
}
