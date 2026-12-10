<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

/**
 * Piano dei conti della partita doppia (add-on Contabilità avanzata), sulle righe degli schemi di bilancio degli enti
 * del Terzo settore: D.M. Lavoro 5/3/2020, Mod. A (stato patrimoniale) e Mod. B (rendiconto gestionale); D.Lgs.
 * 117/2017 art. 13; principio OIC 35. DA FAR CONTROLLARE AI CONSULENTI prima di accendere, compreso il legame di partenza
 * delle categorie della prima nota ({@see self::defaultFor()}).
 *
 * I conti di base non si cambiano: l'associazione aggiunge sottoconti («codice del conto.n»). Codici: «SP.» stato
 * patrimoniale, «RG.» rendiconto gestionale, con la lettera e il numero della riga dello schema.
 *
 * @phpstan-type Account array{code: string, name: string, nature: string, section: string}
 */
final class ChartRules
{
    public const ASSET = 'asset';

    public const LIABILITY = 'liability';

    public const COST = 'cost';

    public const REVENUE = 'revenue';

    // Conti usati dalle scritture automatiche.
    public const CASH = 'SP.C.IV.3';

    public const BANK = 'SP.C.IV.1';

    public const VAT_CREDIT = 'SP.C.II.9';

    public const VAT_DEBT = 'SP.DB.9';

    public const FUNDS = 'SP.FR.3';

    /** Altri debiti e risconti passivi: gli altri conti possibili dei fondi per i rimborsi (D23, 10/12/2026). */
    public const OTHER_DEBTS = 'SP.DB.12';

    public const DEFERRED_INCOME = 'SP.E';

    /** Crediti verso associati: le quote dei soci ancora da incassare (F). */
    public const MEMBER_RECEIVABLE = 'SP.C.II.2';

    /** Sopravvenienze passive e perdite su crediti: nel Mod. B stanno negli oneri diversi di gestione (A.7). */
    public const CONTINGENT_LOSS = 'RG.A.C7';

    /** Sopravvenienze attive: nel Mod. B stanno negli altri ricavi, rendite e proventi (A.10). */
    public const CONTINGENT_GAIN = 'RG.A.R10';

    /** Debito verso i volontari per i rimborsi spese approvati e non ancora pagati a fine anno (altri debiti). */
    public const REFUND_DEBT = 'SP.DB.12';

    public const ACCRUALS = 'RG.A.C6';

    public const OPENING = 'SP.PN.III.1';

    public const RESULT = 'SP.PN.IV';

    /**
     * Il risultato degli anni prima che l'assemblea non ha ancora destinato: alla riapertura il risultato dell'anno prima
     * arriva qui e resta finché l'ente non registra la delibera con una scrittura libera (per esempio verso le riserve di
     * avanzi). Decisione del titolare, 3/12/2026, al posto del passaggio diretto nelle riserve. DA FAR CONTROLLARE AI
     * CONSULENTI: voce del patrimonio netto (A.IV del Mod. A, D.M. 5/3/2020) tenuta a parte da quella dell'anno.
     */
    public const PENDING_RESULT = 'SP.PN.IV.P';

    public const DEPRECIATION = 'RG.A.C5';

    // Minusvalenza di un bene dismesso prima della fine dell'ammortamento.
    public const DISPOSAL_LOSS = 'RG.D.C6';

    public const NATURE_LABELS = [self::ASSET => 'Attivo', self::LIABILITY => 'Passivo', self::COST => 'Costo', self::REVENUE => 'Ricavo'];

    /** Sezioni degli schemi, nell'ordine di stampa. */
    public const SECTIONS = [
        'SP.A' => 'A) Quote associative o apporti ancora dovuti',
        'SP.B' => 'B) Immobilizzazioni',
        'SP.C' => 'C) Attivo circolante',
        'SP.D' => 'D) Ratei e risconti attivi',
        'SP.PN' => 'A) Patrimonio netto',
        'SP.FR' => 'B) Fondi per rischi e oneri',
        'SP.TFR' => 'C) Trattamento di fine rapporto di lavoro subordinato',
        'SP.DB' => 'D) Debiti',
        'SP.E' => 'E) Ratei e risconti passivi',
        'RG.A' => 'A) Attività di interesse generale',
        'RG.B' => 'B) Attività diverse',
        'RG.C' => 'C) Attività di raccolta fondi',
        'RG.D' => 'D) Attività finanziarie e patrimoniali',
        'RG.E' => 'E) Supporto generale',
        'RG.I' => 'Imposte',
    ];

    /**
     * I conti di base. Natura: attivo, passivo (patrimonio netto compreso), costo, ricavo.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}> codice, nome, natura, sezione
     */
    private const BASE = [
        // Stato patrimoniale, attivo.
        ['SP.A', 'Quote associative o apporti ancora dovuti', self::ASSET, 'SP.A'],
        ['SP.B.I', 'Immobilizzazioni immateriali', self::ASSET, 'SP.B'],
        ['SP.B.I.F', 'Fondo ammortamento delle immobilizzazioni immateriali (in diminuzione)', self::ASSET, 'SP.B'],
        ['SP.B.II', 'Immobilizzazioni materiali', self::ASSET, 'SP.B'],
        ['SP.B.II.F', 'Fondo ammortamento delle immobilizzazioni materiali (in diminuzione)', self::ASSET, 'SP.B'],
        ['SP.B.III', 'Immobilizzazioni finanziarie', self::ASSET, 'SP.B'],
        ['SP.C.I', 'Rimanenze', self::ASSET, 'SP.C'],
        ['SP.C.II.1', 'Crediti verso utenti e clienti', self::ASSET, 'SP.C'],
        ['SP.C.II.2', 'Crediti verso associati e fondatori', self::ASSET, 'SP.C'],
        ['SP.C.II.3', 'Crediti verso enti pubblici', self::ASSET, 'SP.C'],
        ['SP.C.II.4', 'Crediti verso soggetti privati per contributi', self::ASSET, 'SP.C'],
        ['SP.C.II.9', 'Crediti tributari', self::ASSET, 'SP.C'],
        ['SP.C.II.10', 'Crediti da 5 per mille', self::ASSET, 'SP.C'],
        ['SP.C.II.12', 'Crediti verso altri', self::ASSET, 'SP.C'],
        ['SP.C.III', 'Attività finanziarie che non costituiscono immobilizzazioni', self::ASSET, 'SP.C'],
        ['SP.C.IV.1', 'Depositi bancari e postali', self::ASSET, 'SP.C'],
        ['SP.C.IV.2', 'Assegni', self::ASSET, 'SP.C'],
        ['SP.C.IV.3', 'Danaro e valori in cassa', self::ASSET, 'SP.C'],
        ['SP.D', 'Ratei e risconti attivi', self::ASSET, 'SP.D'],
        // Stato patrimoniale, passivo.
        ['SP.PN.I', 'Fondo di dotazione dell\'ente', self::LIABILITY, 'SP.PN'],
        ['SP.PN.II.1', 'Riserve statutarie', self::LIABILITY, 'SP.PN'],
        ['SP.PN.II.2', 'Riserve vincolate per decisione degli organi istituzionali', self::LIABILITY, 'SP.PN'],
        ['SP.PN.II.3', 'Riserve vincolate destinate da terzi', self::LIABILITY, 'SP.PN'],
        ['SP.PN.III.1', 'Riserve di utili o avanzi di gestione', self::LIABILITY, 'SP.PN'],
        ['SP.PN.III.2', 'Altre riserve', self::LIABILITY, 'SP.PN'],
        ['SP.PN.IV', 'Avanzo/disavanzo d\'esercizio', self::LIABILITY, 'SP.PN'],
        ['SP.PN.IV.P', 'Avanzo/disavanzo d\'esercizi precedenti da destinare', self::LIABILITY, 'SP.PN'],
        ['SP.FR.1', 'Fondi per trattamento di quiescenza e obblighi simili', self::LIABILITY, 'SP.FR'],
        ['SP.FR.2', 'Fondi per imposte, anche differite', self::LIABILITY, 'SP.FR'],
        ['SP.FR.3', 'Altri fondi per rischi e oneri', self::LIABILITY, 'SP.FR'],
        ['SP.TFR', 'Trattamento di fine rapporto di lavoro subordinato', self::LIABILITY, 'SP.TFR'],
        ['SP.DB.1', 'Debiti verso banche', self::LIABILITY, 'SP.DB'],
        ['SP.DB.2', 'Debiti verso altri finanziatori', self::LIABILITY, 'SP.DB'],
        ['SP.DB.3', 'Debiti verso associati e fondatori per finanziamenti', self::LIABILITY, 'SP.DB'],
        ['SP.DB.5', 'Debiti per erogazioni liberali condizionate', self::LIABILITY, 'SP.DB'],
        ['SP.DB.6', 'Acconti', self::LIABILITY, 'SP.DB'],
        ['SP.DB.7', 'Debiti verso fornitori', self::LIABILITY, 'SP.DB'],
        ['SP.DB.9', 'Debiti tributari', self::LIABILITY, 'SP.DB'],
        ['SP.DB.10', 'Debiti verso istituti di previdenza e di sicurezza sociale', self::LIABILITY, 'SP.DB'],
        ['SP.DB.11', 'Debiti verso dipendenti e collaboratori', self::LIABILITY, 'SP.DB'],
        ['SP.DB.12', 'Altri debiti', self::LIABILITY, 'SP.DB'],
        ['SP.E', 'Ratei e risconti passivi', self::LIABILITY, 'SP.E'],
        // Rendiconto gestionale: A) attività di interesse generale.
        ['RG.A.C1', 'Materie prime, sussidiarie, di consumo e di merci', self::COST, 'RG.A'],
        ['RG.A.C2', 'Servizi', self::COST, 'RG.A'],
        ['RG.A.C3', 'Godimento beni di terzi', self::COST, 'RG.A'],
        ['RG.A.C4', 'Personale', self::COST, 'RG.A'],
        ['RG.A.C5', 'Ammortamenti', self::COST, 'RG.A'],
        ['RG.A.C6', 'Accantonamenti per rischi ed oneri', self::COST, 'RG.A'],
        ['RG.A.C7', 'Oneri diversi di gestione', self::COST, 'RG.A'],
        ['RG.A.R1', 'Proventi da quote associative e apporti dei fondatori', self::REVENUE, 'RG.A'],
        ['RG.A.R2', 'Proventi dagli associati per attività mutuali', self::REVENUE, 'RG.A'],
        ['RG.A.R3', 'Ricavi per prestazioni e cessioni ad associati e fondatori', self::REVENUE, 'RG.A'],
        ['RG.A.R4', 'Erogazioni liberali', self::REVENUE, 'RG.A'],
        ['RG.A.R5', 'Proventi del 5 per mille', self::REVENUE, 'RG.A'],
        ['RG.A.R6', 'Contributi da soggetti privati', self::REVENUE, 'RG.A'],
        ['RG.A.R7', 'Ricavi per prestazioni e cessioni a terzi', self::REVENUE, 'RG.A'],
        ['RG.A.R8', 'Contributi da enti pubblici', self::REVENUE, 'RG.A'],
        ['RG.A.R9', 'Proventi da contratti con enti pubblici', self::REVENUE, 'RG.A'],
        ['RG.A.R10', 'Altri ricavi, rendite e proventi', self::REVENUE, 'RG.A'],
        // B) attività diverse.
        ['RG.B.C1', 'Materie prime, sussidiarie, di consumo e di merci (attività diverse)', self::COST, 'RG.B'],
        ['RG.B.C2', 'Servizi (attività diverse)', self::COST, 'RG.B'],
        ['RG.B.C7', 'Oneri diversi di gestione (attività diverse)', self::COST, 'RG.B'],
        ['RG.B.R1', 'Ricavi per prestazioni e cessioni ad associati e fondatori (attività diverse)', self::REVENUE, 'RG.B'],
        ['RG.B.R3', 'Ricavi per prestazioni e cessioni a terzi (attività diverse)', self::REVENUE, 'RG.B'],
        ['RG.B.R6', 'Altri ricavi, rendite e proventi (attività diverse)', self::REVENUE, 'RG.B'],
        // C) raccolta fondi.
        ['RG.C.C1', 'Oneri per raccolte fondi abituali', self::COST, 'RG.C'],
        ['RG.C.C2', 'Oneri per raccolte fondi occasionali', self::COST, 'RG.C'],
        ['RG.C.R1', 'Proventi da raccolte fondi abituali', self::REVENUE, 'RG.C'],
        ['RG.C.R2', 'Proventi da raccolte fondi occasionali', self::REVENUE, 'RG.C'],
        // D) attività finanziarie e patrimoniali.
        ['RG.D.C1', 'Oneri su rapporti bancari', self::COST, 'RG.D'],
        ['RG.D.C6', 'Altri oneri finanziari e patrimoniali', self::COST, 'RG.D'],
        ['RG.D.R1', 'Proventi da rapporti bancari', self::REVENUE, 'RG.D'],
        ['RG.D.R5', 'Altri proventi finanziari e patrimoniali', self::REVENUE, 'RG.D'],
        // E) supporto generale.
        ['RG.E.C1', 'Materie prime, sussidiarie, di consumo e di merci (supporto generale)', self::COST, 'RG.E'],
        ['RG.E.C2', 'Servizi (supporto generale)', self::COST, 'RG.E'],
        ['RG.E.C3', 'Godimento beni di terzi (supporto generale)', self::COST, 'RG.E'],
        ['RG.E.C4', 'Personale (supporto generale)', self::COST, 'RG.E'],
        ['RG.E.C5', 'Ammortamenti (supporto generale)', self::COST, 'RG.E'],
        ['RG.E.C7', 'Altri oneri (supporto generale)', self::COST, 'RG.E'],
        ['RG.E.R2', 'Altri proventi di supporto generale', self::REVENUE, 'RG.E'],
        ['RG.I', 'Imposte', self::COST, 'RG.I'],
    ];

    /**
     * I conti di base, nell'ordine degli schemi.
     *
     * @return list<Account>
     */
    public static function base(): array
    {
        return array_values(array_map(static fn (array $a): array => ['code' => $a[0], 'name' => $a[1], 'nature' => $a[2], 'section' => $a[3]], self::BASE));
    }

    public static function exists(string $code): bool
    {
        foreach (self::BASE as $a) {
            if ($a[0] === $code) {
                return true;
            }
        }

        return false;
    }

    /** Il conto di base di un codice (anche di un sottoconto «codice.n»), o null. */
    public static function baseOf(string $code): ?string
    {
        if (self::exists($code)) {
            return $code;
        }
        $pos = strrpos($code, '.');

        return $pos === false ? null : (self::exists(substr($code, 0, $pos)) && preg_match('/^\d{1,3}$/', substr($code, $pos + 1)) === 1 ? substr($code, 0, $pos) : null);
    }

    /** Natura del conto di base: attivo, passivo, costo o ricavo. */
    public static function nature(string $code): ?string
    {
        $base = self::baseOf($code);
        foreach (self::BASE as $a) {
            if ($a[0] === $base) {
                return $a[2];
            }
        }

        return null;
    }

    /** Conti economici (rendiconto gestionale) o patrimoniali. */
    public static function isEconomic(string $code): bool
    {
        $n = self::nature($code);

        return $n === self::COST || $n === self::REVENUE;
    }

    /**
     * Il conto di partenza per una categoria della prima nota, dalla sua natura e dal verso del movimento.
     * Da far controllare ai consulenti: l'associazione lo cambia categoria per categoria.
     */
    public static function defaultFor(string $categoryKind, bool $income): string
    {
        return match ($categoryKind) {
            'membership' => 'RG.A.R1',
            'activity_fee' => 'RG.A.R3',
            'donation' => 'RG.A.R4',
            'other_income' => 'RG.A.R10',
            'member_reimbursement' => 'RG.A.C7',
            'activity_cost' => 'RG.A.C2',
            'general_cost' => 'RG.E.C2',
            default => $income ? 'RG.A.R10' : 'RG.A.C7',
        };
    }

    /** Il conto delle disponibilità liquide di un conto della prima nota: la cassa in cassa, il resto in banca. */
    public static function financialFor(string $accountType): string
    {
        return $accountType === 'cash' ? self::CASH : self::BANK;
    }

    /**
     * Saldo con il segno della natura: attivo e costi in dare, passivo e ricavi in avere.
     */
    public static function balance(string $code, int $debit, int $credit): int
    {
        $n = self::nature($code);

        return $n === self::ASSET || $n === self::COST ? $debit - $credit : $credit - $debit;
    }
}
