<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CoinName;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Crediti\Rules\CoinYearEnd;
use App\Modules\Crediti\Rules\CreditRules;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Vedi Credits (dal plugin, Credits). Il saldo è la somma dei movimenti; ogni scrittura prende, dentro la sua transazione, un
 * blocco della persona (pg_advisory_xact_lock): la spesa e la rettifica in meno rileggono il saldo sotto il blocco.
 *
 * La funzione si accende con l'interruttore della piattaforma per l'associazione (Features, Feature::Credits), nei piani
 * Media e Grande (come i due Pro del plugin) con il pacchetto area soci; «accesa anche fuori piano» salta il piano.
 */
final readonly class CreditService implements Credits
{
    public const NAME_SINGULAR = 'crediti.coin_singular';

    public const NAME_PLURAL = 'crediti.coin_plural';

    /** IVA dei pacchetti (decisione del titolare 1/12/2026): null = senza IVA, di partenza anche con la partita IVA; altrimenti l'aliquota. */
    public const PACKS_VAT = 'crediti.packs_vat';

    /** A fine anno sociale la moneta resta valida («keep», di partenza) o quella non usata scade («expire»). */
    public const YEAR_END = 'crediti.year_end';

    /** Il giorno in cui la scadenza è stata accesa: scadono solo gli anni sociali che finiscono da quel giorno in poi. */
    public const YEAR_END_SINCE = 'crediti.year_end_since';

    /** I piani con la moneta interna (i due Pro del plugin). */
    public const PLANS = ['media', 'grande'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private Entitlements $entitlements,
        private AuditLog $audit,
        private Ledger $ledger,
        private Members $members,
        private Features $features,
        private OrgFiscal $fiscal,
    ) {}

    public function enabled(): bool
    {
        $org = $this->context->current();

        if ($org === null || ! $this->features->enabled(Feature::Credits, $org->id)) {
            return false;
        }
        // «Accesa anche fuori piano» (solo l'associazione di prova interna): il piano non si controlla.
        if ($this->features->ignoresPlan(Feature::Credits, $org->id)) {
            return true;
        }
        $rights = $this->entitlements->for($org->id);
        // Come nel plugin (decisione del titolare, 30/11/2026): solo nei piani che corrispondono ai due Pro, Media e Grande.
        // Diritti senza piano (la demo, i vecchi abbonamenti): vale il pacchetto area soci.
        if ($rights->plan !== null) {
            return in_array($rights->plan, self::PLANS, true) && $rights->has(Package::MemberArea);
        }

        return $rights->has(Package::MemberArea);
    }

    public function coinName(): CoinName
    {
        $s = $this->settings->get(self::NAME_SINGULAR);
        $p = $this->settings->get(self::NAME_PLURAL);
        $s = is_string($s) ? $s : '';
        $p = is_string($p) ? $p : '';

        // Scritto uno solo dei due: vale per entrambi.
        return new CoinName($s !== '' ? $s : ($p !== '' ? $p : CoinName::SINGULAR), $p !== '' ? $p : ($s !== '' ? $s : CoinName::PLURAL));
    }

    public function balance(string $personId): int
    {
        $sum = $this->connection()->table('app.credit_entries')->where('person_id', $personId)->sum('delta');

        return is_numeric($sum) ? (int) $sum : 0;
    }

    public function spend(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string
    {
        $this->assertQuantity($credits);
        // Per spendere serve la tessera valida, ovunque (decisione dell'Audit del 30/11/2026).
        if (! $this->members->isActive($personId)) {
            throw new CreditError('La tua tessera non è valida: per spendere '.$this->coinName()->plural.' rinnova la quota associativa in segreteria o dalla tua area soci.');
        }

        return $this->write($personId, -$credits, 'spend', $label, $refType, $refId, null, true);
    }

    public function refund(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string
    {
        $this->assertQuantity($credits);

        return $this->write($personId, $credits, 'refund', $label, $refType, $refId, null, false);
    }

    public function buy(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string
    {
        $this->assertQuantity($credits);

        return $this->write($personId, $credits, 'buy', $label, $refType, $refId, null, false);
    }

    /** Rettifica a mano: si aggiunge o si toglie una quantità con il motivo; il saldo non scende sotto zero. */
    public function grant(string $personId, int $credits, string $label): string
    {
        if ($credits <= 0) {
            throw new CreditError('Indica la quantità da aggiungere o togliere.');
        }

        return $this->adjust($personId, $credits, $label, null);
    }

    public function adjust(string $personId, int $delta, string $note, ?string $userId): string
    {
        $note = trim($note);
        if ($delta === 0 || abs($delta) > self::MAX) {
            throw new CreditError('Indica la quantità da aggiungere o togliere.');
        }
        if ($note === '') {
            throw new CreditError('Scrivi il motivo della rettifica.');
        }

        return $this->write($personId, $delta, 'adjust', mb_substr($note, 0, 190), 'adjust', null, $userId, $delta < 0);
    }

    /** @return list<array{credits: int, price_cents: int}> */
    public function packs(): array
    {
        return array_values($this->connection()->table('app.credit_packs')->orderBy('credits')->get(['credits', 'price_cents'])
            ->map(static fn (object $r): array => ['credits' => self::int($r, 'credits'), 'price_cents' => self::int($r, 'price_cents')])->all());
    }

    /** Sostituisce il listino con quello scritto nel modulo («10 = 10,00», una riga per pacchetto). */
    public function savePacks(string $text): void
    {
        $packs = CreditRules::parsePacks($text);
        $org = $this->context->require()->id;
        $this->connection()->transaction(function () use ($packs, $org): void {
            $this->connection()->table('app.credit_packs')->delete();
            foreach ($packs as $p) {
                $this->connection()->table('app.credit_packs')->insert(['org_id' => $org, 'id' => Str::uuid7()->toString()] + $p);
            }
        });
        $this->audit->record('credits.packs', null, null, ['packs' => count($packs)]);
    }

    /**
     * L'aliquota IVA dei pacchetti: null = senza IVA. Senza partita IVA, o con un'aliquota tolta dall'elenco di Aspetto
     * fiscale, i pacchetti tornano senza IVA (come ResourceVat::usable).
     */
    public function packsVat(): ?int
    {
        $rate = $this->settings->get(self::PACKS_VAT);
        if (! is_int($rate) || ! $this->fiscal->hasVat() || ! $this->fiscal->allows($rate)) {
            return null;
        }

        return $rate;
    }

    /**
     * Pacchetti senza IVA (null) o con IVA all'aliquota scelta: vale dagli acquisti successivi, quelli registrati non cambiano.
     * La parte fiscale e contrattuale è dell'associazione: il gestionale registra la scelta.
     *
     * @throws CreditError
     */
    public function savePacksVat(?int $rate): void
    {
        if ($rate !== null && ! $this->fiscal->hasVat()) {
            throw new CreditError('Senza partita IVA l\'IVA non si applica.');
        }
        if (! $this->fiscal->allows($rate)) {
            throw new CreditError('L\'aliquota IVA '.$rate.'% non è tra quelle scelte in Aspetto fiscale.');
        }
        $this->settings->set(self::PACKS_VAT, $rate);
        $this->audit->record('credits.packs_vat', null, null, ['rate' => $rate]);
    }

    /** Salva il nome della moneta e restituisce l'avviso se somiglia a una valuta ('' se no). */
    public function saveName(string $singular, string $plural): string
    {
        $singular = CreditRules::cleanName($singular);
        $plural = CreditRules::cleanName($plural);
        $this->settings->set(self::NAME_SINGULAR, $singular);
        $this->settings->set(self::NAME_PLURAL, $plural);
        $this->audit->record('credits.name', null, null, []);
        $name = $this->coinName();

        return CreditRules::nameWarning($name->singular) !== '' ? CreditRules::nameWarning($name->singular) : CreditRules::nameWarning($name->plural);
    }

    /**
     * Vendita di un pacchetto (in segreteria o online): l'entrata in prima nota come «Altre entrate», poi le unità sul saldo
     * del socio, nella stessa transazione. La riga porta l'aliquota dei pacchetti scelta in quel momento (packsVat, di partenza
     * senza IVA): il prezzo è quello che il socio paga, con l'IVA contenuta.
     *
     * @param  string  $refType  desk (segreteria) o payment (online)
     * @return string|null il numero di ricevuta
     */
    public function sell(string $personId, int $credits, int $cents, string $accountId, string $date, ?string $method, ?string $userId, string $refType): ?string
    {
        $this->assertQuantity($credits);
        $this->assertMember($personId);
        if ($cents <= 0) {
            throw new CreditError('Scegli uno dei pacchetti in vendita.');
        }
        $category = $this->ledger->categoryFor(CategoryKind::OtherIncome)
            ?? throw new CreditError('Manca la voce «Altre entrate» in prima nota e non si ricrea da sola: scrivi all\'assistenza.');
        $name = $this->coinName();
        $online = $refType === 'payment';
        $vatRate = $this->packsVat();

        return $this->connection()->transaction(function () use ($personId, $credits, $cents, $accountId, $date, $method, $userId, $refType, $category, $name, $online, $vatRate): ?string {
            try {
                // Ricavo all'acquisto (Q-C, decisione del titolare 4/12/2026): competenza = mese dell'incasso, nessun mese
                // dopo e quindi nessun risconto della moneta non usata a fine anno. DA FAR CONTROLLARE AI CONSULENTI.
                $result = $this->ledger->recordIncome(new Income($date, $accountId, [new IncomeLine($category, $cents, 'Acquisto '.$name->plural.': '.$credits, null, $vatRate)],
                    $method !== null && $method !== '' ? PaymentMethod::from($method) : null, $personId));
            } catch (LedgerError $e) {
                throw new CreditError($e->getMessage(), 0, $e);
            }
            $label = $online ? 'Acquisto online di '.$name->n($credits) : 'Acquisto di '.$name->n($credits).' in segreteria';
            $this->write($personId, $credits, 'buy', $label, $refType, $result['transactions'][0] ?? null, $userId, false);
            if (! $online) {
                $this->audit->record('credits.sold', null, null, ['credits' => $credits, 'cents' => $cents, 'vat_rate' => $vatRate]);
            }

            return $result['receipt'];
        });
    }

    /**
     * La riga d'incasso di un pacchetto venduto dalla cassa della segreteria (PayableDues::line), come la vendita in
     * segreteria: funzione accesa, solo ai soci, un pacchetto del listino. Le unità si danno intere, quindi incassato più
     * sconto fanno proprio il prezzo del pacchetto: né di più né di meno. Non registra niente.
     *
     * @return array{category_id: string, person_id: string, activity_id: null, competence_month: null, description: string}
     *
     * @throws CreditError
     */
    public function packLine(string $personId, int $credits, int $cents, int $discountCents): array
    {
        if (! $this->enabled()) {
            throw new CreditError('La moneta interna non è attiva.');
        }
        $this->assertQuantity($credits);
        $this->assertMember($personId);
        $price = null;
        foreach ($this->packs() as $p) {
            if ($p['credits'] === $credits) {
                $price = $p['price_cents'];
            }
        }
        if ($price === null) {
            throw new CreditError('Scegli uno dei pacchetti in vendita.');
        }
        if ($cents < 0 || $discountCents < 0 || $cents + $discountCents !== $price) {
            throw new CreditError('Il pacchetto costa '.Money::format($price).': importo e sconto insieme devono fare il prezzo.');
        }
        $category = $this->ledger->categoryFor(CategoryKind::OtherIncome)
            ?? throw new CreditError('Manca la voce «Altre entrate» in prima nota e non si ricrea da sola: scrivi all\'assistenza.');

        return ['category_id' => $category, 'person_id' => $personId, 'activity_id' => null, 'competence_month' => null, 'description' => 'Acquisto '.$this->coinName()->plural.': '.$credits];
    }

    /**
     * Le unità del pacchetto sul saldo del socio, legate al movimento appena registrato dalla cassa (nella stessa
     * transazione), come sell() in segreteria. Nessun secondo movimento.
     *
     * @throws CreditError
     */
    public function attachSale(string $personId, int $credits, string $transactionId, ?string $userId): void
    {
        $this->assertQuantity($credits);
        $this->write($personId, $credits, 'buy', 'Acquisto di '.$this->coinName()->n($credits).' in segreteria', 'desk', $transactionId, $userId, false);
        $this->audit->record('credits.sold', null, null, ['credits' => $credits, 'cents' => $this->ledger->liveAmounts([$transactionId])[$transactionId] ?? 0]);
    }

    /**
     * Le persone, tra queste, che sono soci (la moneta è solo dei soci): id => nome.
     *
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function members(array $personIds): array
    {
        $out = [];
        foreach ($this->connection()->table('app.people')->whereIn('id', array_values(array_filter($personIds, Str::isUuid(...))))->whereNull('deleted_at')
            ->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'type']) as $p) {
            if (MemberType::tryFrom(self::str($p, 'type'))?->isMember() === true) {
                $out[self::str($p, 'id')] = trim(self::str($p, 'first_name').' '.self::str($p, 'last_name'));
            }
        }

        return $out;
    }

    /**
     * Gli ultimi movimenti di una persona (area soci).
     *
     * @return list<array{date: string, label: string, delta: int}>
     */
    public function recent(string $personId, int $limit = 8): array
    {
        return array_values($this->connection()->table('app.credit_entries')->where('person_id', $personId)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
            ->get(['created_at', 'label', 'delta'])
            ->map(static fn (object $r): array => ['date' => self::str($r, 'created_at'), 'label' => self::str($r, 'label'), 'delta' => self::int($r, 'delta')])->all());
    }

    public function summary(string $personId): ?array
    {
        if (! $this->enabled() || $this->members([$personId]) === []) {
            return null;
        }
        $name = $this->coinName();
        $balance = $this->balance($personId);

        $since = $this->expirySince();
        $expires = $since !== null && $balance > 0 ? CoinYearEnd::yearOf(now('Europe/Rome')->toDateString(), $this->fiscal->startMonth())['end'] : null;

        return ['plural' => $name->plural, 'balance' => $balance, 'balance_label' => $name->n($balance), 'packs' => $this->packs() !== [], 'recent' => $this->recent($personId),
            'expires_on' => $expires];
    }

    public function expirySince(): ?string
    {
        $since = $this->settings->get(self::YEAR_END_SINCE);

        return $this->settings->get(self::YEAR_END) === 'expire' && is_string($since) && $since !== '' ? $since : null;
    }

    /**
     * Scadenza a fine anno sociale (dal plugin, CoinExpiry::expire): toglie il saldo che la persona aveva a fine anno
     * ($atYearEnd), mai più di quello di adesso, con una voce «Scaduti…» ($label); una sola per persona e anno. Nessun
     * movimento in prima nota. Restituisce le unità scadute (0 se non c'era niente o se è già fatto).
     *
     * @throws CreditError
     */
    public function expireBalance(string $personId, int $atYearEnd, string $label): int
    {
        $org = $this->context->require()->id;

        return $this->connection()->transaction(function () use ($org, $personId, $atYearEnd, $label): int {
            $this->lock($org, $personId);
            if ($this->connection()->table('app.credit_entries')->where('person_id', $personId)->where('kind', 'expire')->where('label', $label)->exists()) {
                return 0;
            }
            $amount = min($atYearEnd, $this->balance($personId));
            if ($amount <= 0) {
                return 0;
            }
            $this->write($personId, -$amount, 'expire', $label, 'year', null, null, false);

            return $amount;
        });
    }

    /**
     * «Riattiva» (dal plugin, CoinExpiry::revive): la moneta scaduta torna nel saldo come nuova, senza incasso e senza prima
     * nota; tutta o in parte, una volta sola per scadenza, con il motivo. Restituisce l'id della voce nuova.
     *
     * @throws CreditError
     */
    public function revive(string $entryId, int $credits, string $reason, ?string $userId): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CreditError('Scrivi il motivo della riattivazione.');
        }
        $e = $this->connection()->table('app.credit_entries')->where('id', $entryId)->where('kind', 'expire')->first(['person_id', 'delta', 'label']);
        $v = $e === null ? [] : get_object_vars($e);
        if (! is_string($v['person_id'] ?? null) || ! is_numeric($v['delta'] ?? null)) {
            throw new CreditError('Scadenza non trovata.');
        }
        $personId = $v['person_id'];
        $max = -(int) $v['delta'];
        $label = is_string($v['label'] ?? null) ? $v['label'] : '';
        $org = $this->context->require()->id;

        $id = $this->connection()->transaction(function () use ($org, $personId, $entryId, $credits, $max, $label, $reason, $userId): string {
            $this->lock($org, $personId);
            if ($this->connection()->table('app.credit_entries')->where('kind', 'revive')->where('ref_id', $entryId)->exists()) {
                throw new CreditError('Questa scadenza è già stata riattivata.');
            }
            if ($credits < 1 || $credits > $max) {
                throw new CreditError('Puoi riattivare al massimo '.$this->coinName()->n($max).'.');
            }

            return $this->write($personId, $credits, 'revive', 'Riattivati da «'.$label.'» — motivo: '.$reason, 'expire', $entryId, $userId, false, mb_substr($reason, 0, 190));
        });
        $this->audit->record('credits.revived', 'app.credit_entries', $id, ['entry' => $entryId, 'credits' => $credits]);

        return $id;
    }

    /**
     * Le scadenze dei soci ancora da riattivare, le più recenti prima, con il nome (pagina AssoCrediti).
     *
     * @return list<array{id: string, person_id: string, name: string, label: string, day: string, left: int}>
     */
    public function revivable(int $limit = 100): array
    {
        return array_values($this->connection()->table('app.credit_entries as e')->join('app.people as p', 'p.id', '=', 'e.person_id')
            ->where('e.kind', 'expire')
            ->whereNotExists(static fn (Builder $q): Builder => $q->from('app.credit_entries as r')->where('r.kind', 'revive')->whereColumn('r.ref_id', 'e.id'))
            ->orderByDesc('e.created_at')->orderBy('p.last_name')->limit($limit)
            ->get(['e.id', 'e.person_id', 'p.first_name', 'p.last_name', 'e.label', 'e.created_at', 'e.delta'])
            ->map(static fn (object $r): array => [
                'id' => self::str($r, 'id'), 'person_id' => self::str($r, 'person_id'), 'name' => trim(self::str($r, 'last_name').' '.self::str($r, 'first_name')),
                'label' => self::str($r, 'label'), 'day' => substr(self::str($r, 'created_at'), 0, 10), 'left' => -self::int($r, 'delta'),
            ])->all());
    }

    /** Quanto è in circolazione: la somma di tutti i saldi. */
    public function outstanding(): int
    {
        $sum = $this->connection()->table('app.credit_entries')->sum('delta');

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /**
     * Gli ultimi movimenti, con il nome del socio.
     *
     * @return list<array{date: string, person_id: string, name: string, kind: string, delta: int, label: string}>
     */
    public function movements(int $limit = 40): array
    {
        return array_values($this->connection()->table('app.credit_entries as e')->join('app.people as p', 'p.id', '=', 'e.person_id')
            ->orderByDesc('e.created_at')->orderByDesc('e.id')->limit($limit)
            ->get(['e.created_at', 'e.person_id', 'p.first_name', 'p.last_name', 'e.kind', 'e.delta', 'e.label'])
            ->map(static fn (object $r): array => [
                'date' => self::str($r, 'created_at'),
                'person_id' => self::str($r, 'person_id'),
                'name' => trim(self::str($r, 'last_name').' '.self::str($r, 'first_name')),
                'kind' => self::str($r, 'kind'),
                'delta' => self::int($r, 'delta'),
                'label' => self::str($r, 'label'),
            ])->all());
    }

    /** La moneta è solo dei soci: gli ospiti non hanno saldo. @throws CreditError */
    public function assertMember(string $personId): void
    {
        $type = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->value('type');
        if (! is_string($type) || MemberType::tryFrom($type)?->isMember() !== true) {
            throw new CreditError($this->coinName()->plural.': solo per i soci.');
        }
    }

    /** Il blocco della persona: due scritture insieme si mettono in fila, il saldo letto dopo è quello vero. */
    private function lock(string $org, string $personId): void
    {
        $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['credits:'.$org.':'.$personId]);
    }

    private function write(string $personId, int $delta, string $kind, string $label, string $refType, ?string $refId, ?string $userId, bool $check, ?string $reason = null): string
    {
        $this->assertMember($personId);
        $org = $this->context->require()->id;
        $id = Str::uuid7()->toString();
        $this->connection()->transaction(function () use ($org, $id, $personId, $delta, $kind, $label, $refType, $refId, $userId, $check, $reason): void {
            $this->lock($org, $personId);
            if ($check) {
                $balance = $this->balance($personId);
                if ($balance + $delta < 0) {
                    $name = $this->coinName();
                    throw new CreditError($kind === 'adjust' ? 'Il saldo non può scendere sotto zero.' : 'Saldo insufficiente: '.$name->n($balance).', ne servono '.(-$delta).'.');
                }
            }
            $this->connection()->table('app.credit_entries')->insert([
                'org_id' => $org, 'id' => $id, 'person_id' => $personId, 'delta' => $delta, 'kind' => $kind,
                'label' => mb_substr($label, 0, 190), 'ref_type' => mb_substr($refType, 0, 16), 'ref_id' => $refId !== null && Str::isUuid($refId) ? $refId : null,
                'created_by' => $userId, 'reason' => $reason,
                // L'ora dell'applicazione: il saldo «a fine anno sociale» si legge da qui.
                'created_at' => now(),
            ]);
        });
        if ($kind !== 'revive') { // la riattivazione ha la sua riga di registro, con la scadenza
            $this->audit->record(match ($kind) {
                'buy' => 'credits.bought', 'spend' => 'credits.spent', 'refund' => 'credits.refunded', 'expire' => 'credits.expired', default => 'credits.adjusted',
            }, 'app.credit_entries', $id, ['delta' => $delta, 'ref' => $refType]);
        }

        return $id;
    }

    private function assertQuantity(int $credits): void
    {
        if ($credits < 1 || $credits > self::MAX) {
            throw new CreditError('Quantità non valida.');
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    private static function str(object $row, string $key): string
    {
        $v = get_object_vars($row)[$key] ?? null;

        return is_string($v) ? $v : '';
    }

    private static function int(object $row, string $key): int
    {
        $v = get_object_vars($row)[$key] ?? null;

        return is_numeric($v) ? (int) $v : 0;
    }
}
