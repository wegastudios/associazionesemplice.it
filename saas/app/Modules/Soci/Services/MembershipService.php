<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Contracts\Suspensions;
use App\Modules\Soci\Models\MemberLevel;
use App\Modules\Soci\Models\Membership;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\ExpiryRules;
use App\Modules\Soci\Rules\SocialYear;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Tesseramento: la tessera di un anno sociale nasce dall'incasso della quota in prima nota (stessa transazione, con
 * ricevuta) o, per casi particolari, a mano. Il fondatore è sempre in regola senza tessera annuale.
 */
final readonly class MembershipService implements Members
{
    public const START_MONTH = 'soci.social_year_start_month';

    public const DEFAULT_FEE = 'soci.membership_fee_cents';

    /** Sconto in percentuale sulla quota dei familiari di un capofamiglia (0 = nessuno; come il plugin). */
    public const FAMILY_DISCOUNT = 'soci.family_discount_pct';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private Ledger $ledger,
        private AuditLog $audit,
        private Auth $auth,
        private OrgFiscal $fiscal,
    ) {}

    /** Mese da cui parte l'anno della tessera: quello dell'anno fiscale (decisione del 18/11/2026). */
    public function startMonth(): int
    {
        return $this->fiscal->startMonth();
    }

    /** Mese da cui partono corsi ed eventi («anno delle attività»): impostazione a parte, non tocca le tessere. */
    public function activityStartMonth(): int
    {
        $month = $this->settings->int(self::START_MONTH, 1);

        return $month >= 1 && $month <= 12 ? $month : 1;
    }

    /**
     * Che tessera si prende oggi, come nel plugin: il socio non sceglie l'anno. Fuori dal periodo di rinnovo anticipato
     * (gli ultimi giorni dell'anno sociale, quanti sono i giorni dell'avviso di scadenza) è quella dell'anno in corso.
     * Nel periodo: chi ha l'anno in corso prende il successivo; chi è nuovo prende il successivo e l'anno in corso gli è
     * regalato; chi aveva solo il precedente paga prima l'anno in corso.
     *
     * @return array{year: string, free: string|null}
     */
    public function renewalPlan(string $personId, ?string $date = null): array
    {
        $day = $date ?? now()->toDateString();
        $current = $this->membershipYear($day);
        $days = ExpiryRules::warnDays($this->settings->get(CertificateService::WARN_DAYS, ExpiryRules::DEFAULT_WARN));
        $left = (int) (new DateTimeImmutable($day))->diff($current->end())->format('%r%a');
        if ($left < 0 || $left > $days) {
            return ['year' => $current->label(), 'free' => null];
        }
        if ($this->holds($personId, $current->label())) {
            return ['year' => $current->next()->label(), 'free' => null];
        }
        if ($this->holds($personId, $current->previous()->label())) {
            return ['year' => $current->label(), 'free' => null];
        }

        return ['year' => $current->next()->label(), 'free' => $current->label()];
    }

    public function holds(string $personId, string $year): bool
    {
        return $this->connection()->table('app.valid_memberships')->where('person_id', $personId)->where('social_year', $year)->exists();
    }

    /** Anno fiscale della tessera che copre quella data. */
    public function membershipYear(?string $date = null): SocialYear
    {
        return SocialYear::forDate($date ?? now()->toDateString(), $this->startMonth());
    }

    public function membershipYearLabel(?string $date = null): string
    {
        return $this->membershipYear($date)->label();
    }

    public function membershipYearInfo(string $label): ?array
    {
        return $this->info($label, $this->startMonth());
    }

    /** Anno delle attività (corsi ed eventi) di quella data. */
    public function socialYear(?string $date = null): SocialYear
    {
        return SocialYear::forDate($date ?? now()->toDateString(), $this->activityStartMonth());
    }

    public function socialYearLabel(?string $date = null): string
    {
        return $this->socialYear($date)->label();
    }

    public function socialYearInfo(string $label): ?array
    {
        return $this->info($label, $this->activityStartMonth());
    }

    /** @return array{label: string, start: string, end: string, months: list<string>, next: string, previous: string}|null */
    private function info(string $label, int $startMonth): ?array
    {
        if (preg_match('/^(\d{4})(\/(\d{4}))?$/', $label, $m) !== 1 || (isset($m[3]) && (int) $m[3] !== (int) $m[1] + 1)) {
            return null;
        }
        $year = SocialYear::fromLabel($label, $startMonth);

        return [
            'label' => $year->label(),
            'start' => $year->start()->format('Y-m-d'),
            'end' => $year->end()->format('Y-m-d'),
            'months' => $year->months(),
            'next' => $year->next()->label(),
            'previous' => $year->previous()->label(),
        ];
    }

    /** Quota del socio: quella del suo livello, se c'è, altrimenti quella dell'associazione. */
    public function feeFor(Person $person): int
    {
        $fee = $this->settings->int(self::DEFAULT_FEE, 0);
        if ($person->level_id !== null) {
            $level = MemberLevel::query()->find($person->level_id);
            if ($level !== null && $level->fee_cents !== null) {
                $fee = $level->fee_cents;
            }
        }
        // Familiare di un capofamiglia ancora socio: quota ridotta dello sconto familiare (come il plugin).
        $pct = $this->familyDiscount();
        if ($fee > 0 && $pct > 0 && $this->isFamilyMember($person)) {
            $fee = (int) round($fee * (100 - $pct) / 100);
        }

        return $fee;
    }

    /** Lo sconto familiare dell'associazione, tra 0 e 100. */
    public function familyDiscount(): int
    {
        return max(0, min(100, $this->settings->int(self::FAMILY_DISCOUNT, 0)));
    }

    /** Il socio fa parte del nucleo di un capofamiglia che è ancora socio? */
    public function isFamilyMember(Person $person): bool
    {
        if ($person->family_head_id === null || $person->family_head_id === $person->id) {
            return false;
        }
        $head = Person::query()->find($person->family_head_id);

        return $head !== null && $head->type->isMember();
    }

    /**
     * Rinnovo con incasso della quota: movimento in prima nota con ricevuta e tessera dell'anno sociale, tutto insieme.
     *
     * @return array{membership_id: string, receipt: string|null, social_year: string}
     */
    public function renewWithPayment(string $personId, string $accountId, ?int $amountCents = null, ?string $date = null, ?string $socialYear = null, ?PaymentMethod $method = null, bool $anyway = false): array
    {
        $person = $this->member($personId);
        // Socio sospeso: va riattivato a mano prima di incassargli la quota (un pagamento online già arrivato si registra lo stesso).
        if (! $anyway && $person->suspended_at !== null && app(Suspensions::class)->isSuspended($person->id)) {
            throw new PeopleError(['Il socio è sospeso: riattivalo dalla sua scheda prima di incassare la quota.']);
        }
        $plan = $socialYear === null ? $this->renewalPlan($person->id, $date) : ['year' => $socialYear, 'free' => null];
        $year = SocialYear::fromLabel($plan['year'], $this->startMonth());
        $amount = $amountCents ?? $this->feeFor($person);
        if ($amount <= 0) {
            throw new PeopleError(['Indica l\'importo della quota (o imposta la quota associativa).']);
        }
        $category = $this->ledger->categoryFor(CategoryKind::Membership) ?? throw new PeopleError(['Manca la voce «Quota associativa» in prima nota.']);
        if ($anyway && $this->holds($person->id, $year->label())) {
            // Pagamento online già incassato per una tessera che il socio ha già: il movimento si registra, la tessera resta quella.
            $income = $this->ledger->recordIncome(new Income($date ?? now()->toDateString(), $accountId,
                [new IncomeLine($category, $amount, 'Quota associativa '.$year->label(), self::competence($year, $date), $this->fiscal->membershipRate())], $method, $person->id));

            return ['membership_id' => '', 'receipt' => $income['receipt'], 'social_year' => $year->label()];
        }
        $this->assertNoMembership($person->id, $year->label());
        $free = $plan['free'] === null || $this->holds($person->id, $plan['free']) ? null : SocialYear::fromLabel($plan['free'], $this->startMonth());

        return $this->connection()->transaction(function () use ($person, $year, $free, $amount, $category, $accountId, $date, $method): array {
            $income = $this->ledger->recordIncome(new Income(
                $date ?? now()->toDateString(),
                $accountId,
                [new IncomeLine($category, $amount, 'Quota associativa '.$year->label(), self::competence($year, $date), $this->fiscal->membershipRate())],
                $method,
                $person->id,
            ));
            $id = $this->insertPaid($person->id, $year, $free, $income['transactions'][0]);

            return ['membership_id' => $id, 'receipt' => $income['receipt'], 'social_year' => $year->label()];
        });
    }

    /**
     * La riga d'incasso della quota per la cassa della segreteria (PayableDues::line): gli stessi controlli di
     * renewWithPayment() per l'anno della voce, che dev'essere quello da rinnovare oggi, senza registrare niente. «Non oltre
     * il dovuto» conta anche lo sconto: incassato più sconto non supera la quota del socio. La cassa non dice la data qui:
     * il mese di competenza si decide rispetto a oggi.
     *
     * @return array{category_id: string, person_id: string, activity_id: null, competence_month: string|null, description: string}
     *
     * @throws PeopleError
     */
    public function paymentLine(string $personId, string $socialYear, int $cents, int $discountCents): array
    {
        if ($cents < 0 || $discountCents < 0 || $cents + $discountCents <= 0) {
            throw new PeopleError(['Indica l\'importo della quota (o imposta la quota associativa).']);
        }
        $person = $this->member($personId);
        if ($person->suspended_at !== null && app(Suspensions::class)->isSuspended($person->id)) {
            throw new PeopleError(['Il socio è sospeso: riattivalo dalla sua scheda prima di incassare la quota.']);
        }
        $year = $this->paidYear($person->id, $socialYear);
        $this->assertNoMembership($person->id, $year->label());
        $fee = $this->feeFor($person);
        if ($fee > 0 && $cents + $discountCents > $fee) {
            throw new PeopleError(['L\'importo supera la quota associativa ('.Money::format($fee).').']);
        }
        $category = $this->ledger->categoryFor(CategoryKind::Membership) ?? throw new PeopleError(['Manca la voce «Quota associativa» in prima nota.']);

        return ['category_id' => $category, 'person_id' => $person->id, 'activity_id' => null, 'competence_month' => self::competence($year, null), 'description' => 'Quota associativa '.$year->label()];
    }

    /**
     * La tessera dell'anno pagata con un movimento già registrato dalla cassa (nella stessa transazione), come in
     * renewWithPayment(): con l'eventuale anno successivo in omaggio. Nessun secondo movimento.
     *
     * @return string l'id della tessera
     *
     * @throws PeopleError
     */
    public function attachPayment(string $personId, string $socialYear, string $transactionId): string
    {
        $person = $this->member($personId);
        $year = $this->paidYear($person->id, $socialYear);
        $this->assertNoMembership($person->id, $year->label());
        $plan = $this->renewalPlan($person->id);
        $free = $plan['free'] === null || $this->holds($person->id, $plan['free']) ? null : SocialYear::fromLabel($plan['free'], $this->startMonth());

        return $this->insertPaid($person->id, $year, $free, $transactionId);
    }

    /** L'anno della voce, se è proprio quello da rinnovare oggi (come sceglie renewWithPayment()). */
    private function paidYear(string $personId, string $socialYear): SocialYear
    {
        if ($this->renewalPlan($personId)['year'] !== $socialYear) {
            throw new PeopleError(['La quota '.$socialYear.' non è quella da rinnovare ora: ricarica le voci da incassare.']);
        }

        return SocialYear::fromLabel($socialYear, $this->startMonth());
    }

    /** La tessera pagata con il movimento e, se c'è, quella dell'anno dopo in omaggio (ultimi giorni dell'anno fiscale). */
    private function insertPaid(string $personId, SocialYear $year, ?SocialYear $free, string $transactionId): string
    {
        $id = $this->insert($personId, $year, 'payment', $transactionId);
        if ($free !== null) {
            $freeId = $this->insert($personId, $free, 'manual', null);
            $this->audit->record('membership.manual', 'app.memberships', $freeId, ['social_year' => $free->label(), 'reason' => 'In omaggio: iscrizione negli ultimi giorni dell\'anno fiscale']);
        }

        return $id;
    }

    /** Tessera senza incasso (socio onorario, quota pagata altrove…): resta traccia nel registro. */
    public function grantManually(string $personId, string $socialYear, string $reason): string
    {
        if (trim($reason) === '') {
            throw new PeopleError(['Indica perché la tessera non passa da un incasso.']);
        }
        $person = $this->member($personId);
        $year = SocialYear::fromLabel($socialYear, $this->startMonth());
        $this->assertNoMembership($person->id, $year->label());

        $id = $this->insert($person->id, $year, 'manual', null);
        $this->audit->record('membership.manual', 'app.memberships', $id, ['social_year' => $year->label(), 'reason' => mb_substr(trim($reason), 0, 200)]);

        return $id;
    }

    /**
     * Tessere senza incasso di un import, in blocco (H10): come grantManually, ma per molte schede con poche query. Chi
     * chiama ha già controllato che siano soci (ordinari o volontari) ancora in associazione; le tessere che ci sono già
     * si saltano. Nel registro va la sola riga riassuntiva dell'import, che scrive chi importa.
     *
     * @param  list<array{0: string, 1: string}>  $pairs  persona e anno fiscale («2026» o «2026/2027»)
     * @return int tessere registrate
     */
    public function grantImported(array $pairs): int
    {
        $startMonth = $this->startMonth();
        $wanted = [];
        foreach ($pairs as [$personId, $label]) {
            $year = SocialYear::fromLabel($label, $startMonth);
            $wanted[$personId.'|'.$year->label()] = [$personId, $year];
        }
        if ($wanted === []) {
            return 0;
        }
        $c = $this->connection();
        $people = array_values(array_unique(array_map(static fn (array $w): string => $w[0], $wanted)));
        foreach ($c->table('app.valid_memberships')->whereIn('person_id', $people)->get(['person_id', 'social_year']) as $valid) {
            unset($wanted[(is_string($valid->person_id ?? null) ? $valid->person_id : '').'|'.(is_string($valid->social_year ?? null) ? $valid->social_year : '')]);
        }
        if ($wanted === []) {
            return 0;
        }

        // Una tessera rimasta senza quota (incasso stornato) non vale più: si chiude, come in assertNoMembership.
        $c->table('app.memberships as m')->whereNull('m.voided_at')
            ->whereNotIn('m.id', fn (Builder $q) => $q->select('id')->from('app.valid_memberships'))
            ->where(static function (Builder $q) use ($wanted): void {
                foreach ($wanted as [$personId, $year]) {
                    $q->orWhere(static fn (Builder $w) => $w->where('m.person_id', $personId)->where('m.social_year', $year->label()));
                }
            })
            ->update(['voided_at' => now()]);

        $c->table('app.memberships')->insert(array_values(array_map(fn (array $w): array => $this->row($w[0], $w[1], 'manual', null), $wanted)));

        return count($wanted);
    }

    /** Toglie una tessera data a mano. Quelle pagate si tolgono stornando la quota in prima nota. */
    public function revoke(string $membershipId): void
    {
        $membership = Membership::query()->whereNull('voided_at')->find($membershipId)
            ?? throw new PeopleError(['Tessera inesistente o già tolta.']);
        if ($membership->source === 'payment') {
            throw new PeopleError(['Questa tessera nasce da un incasso: annulla la quota in prima nota.']);
        }
        $this->connection()->table('app.memberships')->where('id', $membership->id)->update(['voided_at' => now()]);
        $this->audit->record('membership.revoked', 'app.memberships', $membership->id, ['social_year' => $membership->social_year]);
    }

    public function isActive(string $personId, ?string $date = null): bool
    {
        $person = Person::query()->find($personId);
        if ($person === null || ! $person->type->isMember() || $person->left_on !== null || $person->suspended_at !== null) {
            return false;
        }
        if ($person->type->isAutoRenewed()) {
            return true;
        }
        $day = $date ?? now()->toDateString();

        return $this->connection()->table('app.valid_memberships')->where('person_id', $personId)
            ->where('valid_from', '<=', $day)->where('valid_to', '>=', $day)->exists();
    }

    /**
     * Tutte le persone attive a quella data (filtro «in regola» / «da rinnovare» dell'elenco soci; contratto Members).
     *
     * @return list<string>
     */
    public function activeIds(?string $date = null): array
    {
        return array_values(array_filter($this->activeQuery($date ?? now()->toDateString())->pluck('p.id')->all(), is_string(...)));
    }

    /** Le persone attive come sottoquery (colonna `id`), da usare in `whereIn`: niente elenco di migliaia di id portato in giro. */
    public function activeSubquery(?string $date = null): Builder
    {
        return $this->activeQuery($date ?? now()->toDateString())->select('p.id');
    }

    public function activeCount(?string $date = null): int
    {
        return $this->activeQuery($date ?? now()->toDateString())->count();
    }

    /**
     * Tra queste persone, quelle attive: una sola query per un'intera pagina dell'elenco.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function activeAmong(array $ids, ?string $date = null): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_filter(
            $this->activeQuery($date ?? now()->toDateString())->whereIn('p.id', $ids)->pluck('p.id')->all(),
            is_string(...),
        ));
    }

    private function activeQuery(string $day): Builder
    {
        return $this->connection()->table('app.people as p')
            ->whereNull('p.deleted_at')->whereNull('p.left_on')->whereNull('p.suspended_at')->whereNull('p.anonymized_at')
            ->where(function (Builder $q) use ($day): void {
                $q->where('p.type', 'founder')->orWhere(function (Builder $q) use ($day): void {
                    $q->whereIn('p.type', ['ordinary', 'volunteer'])->whereExists(function (Builder $e) use ($day): void {
                        $e->selectRaw('1')->from('app.valid_memberships as m')->whereColumn('m.person_id', 'p.id')
                            ->where('m.valid_from', '<=', $day)->where('m.valid_to', '>=', $day);
                    });
                });
            });
    }

    /** @return list<array{id: string, social_year: string, valid_to: string, source: string, valid: bool, replaced_by: string|null}> */
    public function history(string $personId): array
    {
        $valid = $this->connection()->table('app.valid_memberships')->where('person_id', $personId)->pluck('id')->all();
        $all = Membership::query()->where('person_id', $personId)->orderByDesc('valid_from')->get();
        $labels = $all->pluck('social_year', 'id')->all();

        return array_values($all->map(static fn (Membership $m): array => [
            'id' => $m->id,
            'social_year' => $m->social_year,
            'valid_to' => $m->valid_to->format('d/m/Y'),
            'source' => $m->source,
            'valid' => in_array($m->id, $valid, true),
            'replaced_by' => $m->superseded_by === null ? null : (is_string($labels[$m->superseded_by] ?? null) ? $labels[$m->superseded_by] : $m->social_year),
        ])->all());
    }

    /**
     * Entrate per competenza (Contabilità avanzata, 4/12/2026): la quota è dell'anno della tessera, quindi il mese di
     * competenza è il suo primo mese; la tessera dell'anno dopo pagata in anticipo diventa un risconto a fine anno.
     * Solo per una tessera che comincia dopo il mese del pagamento: negli altri casi il mese del pagamento basta.
     */
    private static function competence(SocialYear $year, ?string $date): ?string
    {
        $month = $year->start()->format('Y-m');

        return $month > substr($date ?? now()->toDateString(), 0, 7) && app(AddOns::class)->enabled(Feature::IncomeAccrual) ? $month : null;
    }

    private function member(string $personId): Person
    {
        $person = Str::isUuid($personId) ? Person::query()->find($personId) : null;
        if ($person === null) {
            throw new PeopleError(['Persona non trovata.']);
        }
        if (! $person->type->isMember()) {
            throw new PeopleError(['Solo i soci hanno la tessera: ospiti, genitori e tutori no.']);
        }
        if ($person->type->isAutoRenewed()) {
            throw new PeopleError(['Il socio fondatore ha la tessera sempre rinnovata.']);
        }
        if ($person->left_on !== null) {
            throw new PeopleError(['Questa persona è uscita dall\'associazione: non può avere la tessera.']);
        }

        return $person;
    }

    private function assertNoMembership(string $personId, string $year): void
    {
        if ($this->connection()->table('app.valid_memberships')->where('person_id', $personId)->where('social_year', $year)->exists()) {
            throw new PeopleError(["Il socio ha già la tessera {$year}."]);
        }

        // Una tessera rimasta senza quota (incasso stornato) non vale più: si chiude, così l'anno si può rinnovare.
        $this->connection()->table('app.memberships as m')
            ->where('m.person_id', $personId)->where('m.social_year', $year)->whereNull('m.voided_at')
            ->whereNotIn('m.id', fn (Builder $q) => $q->select('id')->from('app.valid_memberships'))
            ->update(['voided_at' => now()]);
    }

    private function insert(string $personId, SocialYear $year, string $source, ?string $transactionId): string
    {
        $row = $this->row($personId, $year, $source, $transactionId);
        $this->connection()->table('app.memberships')->insert($row);

        return $row['id'];
    }

    /** @return array{org_id: string, id: string, person_id: string, social_year: string, valid_from: string, valid_to: string, source: string, transaction_id: string|null, created_by: string|null} */
    private function row(string $personId, SocialYear $year, string $source, ?string $transactionId): array
    {
        $userId = $this->auth->guard()->id();

        return [
            'org_id' => $this->context->require()->id,
            'id' => Str::uuid7()->toString(),
            'person_id' => $personId,
            'social_year' => $year->label(),
            'valid_from' => $year->start()->format('Y-m-d'),
            'valid_to' => $year->end()->format('Y-m-d'),
            'source' => $source,
            'transaction_id' => $transactionId,
            'created_by' => is_string($userId) ? $userId : null,
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
