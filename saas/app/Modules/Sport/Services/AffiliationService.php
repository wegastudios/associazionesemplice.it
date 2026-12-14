<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\MemberProfiles;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\People;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Sport\Models\Affiliation;
use App\Modules\Sport\Models\BodyCard;
use App\Modules\Sport\Rules\AffiliationRules;
use App\Modules\Sport\Rules\Expiry;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Affiliazioni agli enti (CONI/RAS, enti di promozione) e tessere dei soci: salvataggio, elenchi con lo stato di
 * scadenza. Dal plugin (Affiliations). Il tutore e l'ospite non sono soci: non si tesserano.
 *
 * @phpstan-type AffRow array{id: string, body: string, body_name: string, code: string, disciplines: string, season: string, expires_on: string|null, cost_cents: int|null, status: string}
 * @phpstan-type CardRow array{id: string, person_id: string, person: string, body: string, body_name: string, card_number: string, card_type: string, season: string, issued_on: string|null, expires_on: string|null, cost_cents: int|null, status: string}
 */
final readonly class AffiliationService
{
    public function __construct(private OrgContext $context, private DatabaseManager $db, private Members $members, private People $people, private MemberProfiles $profiles, private ActivityParticipants $participants) {}

    public static function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    /**
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function saveAffiliation(?string $id, array $in): Affiliation
    {
        $d = AffiliationRules::cleanAffiliation($in);
        if ($id !== null) {
            $a = Affiliation::query()->whereNull('deleted_at')->find($id);
            if ($a === null) {
                throw new InvalidArgumentException('Affiliazione non trovata.');
            }
            self::assertFreeAffiliation($d, $id);
            $a->update($d);

            return $a;
        }
        self::assertFreeAffiliation($d, null);

        return Affiliation::query()->create($d);
    }

    /** @param  array{body: string, body_label: string, season: string}  $d */
    private static function assertFreeAffiliation(array $d, ?string $except): void
    {
        $q = Affiliation::query()->whereNull('deleted_at')->where('body', $d['body'])->where('body_label', $d['body_label'])->where('season', $d['season']);
        if ($except !== null) {
            $q->where('id', '!=', $except);
        }
        if ($q->exists()) {
            throw new InvalidArgumentException("C'è già un'affiliazione a questo ente per la stessa stagione: modificala invece di aggiungerne un'altra.");
        }
    }

    /** @throws InvalidArgumentException */
    public function deleteAffiliation(string $id): void
    {
        $a = Affiliation::query()->whereNull('deleted_at')->find($id);
        if ($a === null) {
            throw new InvalidArgumentException('Affiliazione non trovata.');
        }
        $a->update(['deleted_at' => now()]);
    }

    /**
     * Affiliazioni, dalla stagione più recente, ciascuna con lo stato di scadenza.
     *
     * @return list<AffRow>
     */
    public function affiliations(string $body = '', string $status = '', ?string $today = null): array
    {
        $today ??= self::today();
        $q = Affiliation::query()->whereNull('deleted_at');
        if ($body !== '' && AffiliationRules::isBody($body)) {
            $q->where('body', $body);
        }
        $out = [];
        foreach ($q->orderByDesc('season')->orderBy('body')->get() as $a) {
            $st = Expiry::status($a->expires_on, $today);
            if ($status === '' || $st === $status) {
                $out[] = ['id' => $a->id, 'body' => $a->body, 'body_name' => AffiliationRules::bodyLabel($a->body, $a->body_label), 'code' => $a->code,
                    'disciplines' => $a->disciplines, 'season' => $a->season, 'expires_on' => $a->expires_on, 'cost_cents' => $a->cost_cents, 'status' => $st];
            }
        }

        return $out;
    }

    /**
     * Tessera un socio attivo presso un ente.
     *
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function addCard(string $personId, array $in): BodyCard
    {
        if (! $this->members->isActive($personId)) {
            throw new InvalidArgumentException('Puoi tesserare solo un socio attivo.');
        }
        $d = AffiliationRules::cleanCard($in);
        if (BodyCard::query()->whereNull('deleted_at')->where('person_id', $personId)->where('body', $d['body'])->where('body_label', $d['body_label'])->where('season', $d['season'])->exists()) {
            throw new InvalidArgumentException('Questo socio ha già una tessera di questo ente per la stessa stagione.');
        }

        return BodyCard::query()->create($d + ['person_id' => $personId]);
    }

    /**
     * Cambia numero, tipo, data e scadenza di una tessera (ente, stagione e costo restano).
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws InvalidArgumentException
     */
    public function updateCard(string $id, array $changes): void
    {
        $c = BodyCard::query()->whereNull('deleted_at')->find($id);
        if ($c === null) {
            throw new InvalidArgumentException('Tessera non trovata.');
        }
        $in = [
            'body' => $c->body, 'body_label' => $c->body_label, 'season' => $c->season, 'cost' => $c->cost_cents === null ? '' : number_format($c->cost_cents / 100, 2, ',', ''),
            'card_number' => $changes['card_number'] ?? $c->card_number, 'card_type' => $changes['card_type'] ?? $c->card_type,
            'issued_on' => array_key_exists('issued_on', $changes) ? $changes['issued_on'] : $c->issued_on,
            'expires_on' => array_key_exists('expires_on', $changes) ? $changes['expires_on'] : $c->expires_on,
        ];
        $c->update(AffiliationRules::cleanCard($in));
    }

    /** @throws InvalidArgumentException */
    public function deleteCard(string $id): void
    {
        $c = BodyCard::query()->whereNull('deleted_at')->find($id);
        if ($c === null) {
            throw new InvalidArgumentException('Tessera non trovata.');
        }
        $c->update(['deleted_at' => now()]);
    }

    /**
     * Tessere con il nome della persona e lo stato. Filtri: ente, stagione, stato.
     *
     * @param  array{body?: string, season?: string, status?: string}  $f
     * @return list<CardRow>
     */
    public function cards(array $f = [], ?string $today = null): array
    {
        $today ??= self::today();
        $q = BodyCard::query()->whereNull('deleted_at');
        if (($f['body'] ?? '') !== '' && AffiliationRules::isBody($f['body'])) {
            $q->where('body', $f['body']);
        }
        if (($f['season'] ?? '') !== '') {
            $q->where('season', $f['season']);
        }
        $rows = $q->orderByDesc('season')->limit(2000)->get();
        $names = $this->names($rows->pluck('person_id')->all());
        $out = [];
        foreach ($rows as $c) {
            $st = Expiry::status($c->expires_on, $today);
            if (($f['status'] ?? '') !== '' && $st !== $f['status']) {
                continue;
            }
            $out[] = ['id' => $c->id, 'person_id' => $c->person_id, 'person' => $names[$c->person_id] ?? '', 'body' => $c->body,
                'body_name' => AffiliationRules::bodyLabel($c->body, $c->body_label), 'card_number' => $c->card_number, 'card_type' => $c->card_type,
                'season' => $c->season, 'issued_on' => $c->issued_on, 'expires_on' => $c->expires_on, 'cost_cents' => $c->cost_cents, 'status' => $st];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['person'], $b['person']) ?: strcmp($b['season'], $a['season']));

        return $out;
    }

    /**
     * Stagioni presenti nelle tessere e nelle affiliazioni, per i filtri (le più recenti per prime).
     *
     * @return list<string>
     */
    public function seasons(): array
    {
        $all = array_merge(
            BodyCard::query()->whereNull('deleted_at')->distinct()->pluck('season')->all(),
            Affiliation::query()->whereNull('deleted_at')->distinct()->pluck('season')->all(),
        );
        $all = array_values(array_unique(array_map(static fn (mixed $s): string => is_string($s) ? $s : '', $all)));
        rsort($all);

        return $all;
    }

    /** Persona eliminata (resa anonima): le sue tessere si cancellano, come nel plugin. */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        BodyCard::query()->where('person_id', $event->personId)->delete();
    }

    /**
     * @param  array<mixed>  $ids
     * @return array<string, string> id => «Cognome Nome»
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));
        $names = [];
        if ($ids === []) {
            return $names;
        }
        foreach ($this->db->connection($this->context->require()->connection)->table('app.people')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $p) {
            if (is_string($p->id ?? null)) {
                $names[$p->id] = trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : ''));
            }
        }

        return $names;
    }

    /**
     * Righe del file per i portali degli enti (intestazione compresa), una per tessera, con gli stessi filtri dell'elenco.
     * Apre i dati personali (codice fiscale, indirizzo): va usato solo per produrre il file.
     *
     * @param  array{body?: string, season?: string, status?: string}  $f
     * @return list<list<string>>
     */
    public function portalRows(array $f = [], ?string $today = null): array
    {
        $today ??= self::today();
        $disciplines = [];
        foreach ($this->affiliations('', '', $today) as $a) {
            $disciplines[$a['body'].'|'.$a['season']] = $a['disciplines'];
        }
        $out = [AffiliationRules::csvHeader()];
        $cards = $this->cards($f, $today);
        $practised = $this->participants->sportsByPerson(array_values(array_unique(array_column($cards, 'person_id'))));
        foreach ($cards as $c) {
            $card = $this->people->card($c['person_id']);
            if ($card === null) {
                continue;
            }
            $details = $this->profiles->details($c['person_id']);
            $mine = $practised[$c['person_id']] ?? ['sport' => '', 'discipline' => ''];
            // Sport e disciplina delle attività della persona; senza disciplina, quelle dell'affiliazione.
            $out[] = AffiliationRules::csvRow($card + ['address' => $details['address'] ?? null, 'phone' => $details['phone'] ?? null], $c['card_type'],
                ['sport' => $mine['sport'], 'discipline' => $mine['discipline'] !== '' ? $mine['discipline'] : ($disciplines[$c['body'].'|'.$c['season']] ?? '')]);
        }

        return $out;
    }

    /**
     * Tessera in blocco tutti i soci attivi presso un ente per una stagione: chi ha già la tessera di quell'ente per quella
     * stagione si salta. Il numero della tessera non si compila (si aggiunge poi, socio per socio).
     *
     * @param  array<string, mixed>  $in
     * @return array{created: int, skipped: int}
     *
     * @throws InvalidArgumentException
     */
    public function addCardsForAllActive(array $in): array
    {
        return $this->createCards($this->members->activeIds(), $in);
    }

    /**
     * Le attività dell'associazione con il numero di iscritti (per scegliere a chi fare la tessera).
     *
     * @return list<array{id: string, name: string, count: int}>
     */
    public function activities(): array
    {
        $out = [];
        foreach ($this->participants->rosters() as $r) {
            $out[] = ['id' => $r['id'], 'name' => $r['name'], 'count' => $r['count']];
        }

        return $out;
    }

    /**
     * Tessera in blocco gli iscritti a una singola attività che sono soci attivi (gli altri e chi ha già la tessera si saltano).
     *
     * @param  array<string, mixed>  $in
     * @return array{created: int, skipped: int}
     *
     * @throws InvalidArgumentException
     */
    public function addCardsForActivity(string $activityId, array $in): array
    {
        foreach ($this->participants->rosters() as $r) {
            if ($r['id'] === $activityId) {
                $active = array_flip($this->members->activeIds());

                return $this->createCards(array_values(array_filter($r['enrolled'], static fn (string $id): bool => isset($active[$id]))), $in, count($r['enrolled']));
            }
        }

        throw new InvalidArgumentException('Attività non trovata.');
    }

    /**
     * @param  list<string>  $candidates
     * @param  array<string, mixed>  $in
     * @return array{created: int, skipped: int}
     */
    private function createCards(array $candidates, array $in, ?int $considered = null): array
    {
        $d = AffiliationRules::cleanCard(['card_number' => ''] + $in);
        $have = BodyCard::query()->whereNull('deleted_at')->where('body', $d['body'])->where('body_label', $d['body_label'])->where('season', $d['season'])
            ->pluck('person_id')->all();
        $targets = AffiliationRules::newCardTargets($candidates, array_values(array_filter($have, 'is_string')));
        foreach ($targets as $personId) {
            BodyCard::query()->create($d + ['person_id' => $personId]);
        }

        return ['created' => count($targets), 'skipped' => ($considered ?? count($candidates)) - count($targets)];
    }
}
