<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Risorse\Contracts\MemberResources;
use App\Modules\Risorse\Contracts\ReservationTickets;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Contracts\Typology;
use App\Modules\Risorse\Models\Reservation;
use App\Modules\Risorse\Models\Resource;
use App\Modules\Risorse\Rules\ResourceRules;
use Illuminate\Support\Str;

/** Le risorse viste dall'area soci (vedi il contratto). */
final readonly class MemberResourcesService implements MemberResources
{
    public function __construct(
        private OrgContext $context,
        private Entitlements $entitlements,
        private ReservationService $reservations,
        private ResourceVat $vat,
        private Credits $credits,
    ) {}

    public function available(): array
    {
        $web = $this->webTypologies();
        if ($web === []) {
            return [];
        }

        return array_values(Resource::query()->whereNull('archived_at')->whereIn('typology', $web)->orderBy('typology')->orderBy('name')->get()
            ->map(fn (Resource $r): array => [
                'id' => $r->id, 'name' => $r->name, 'typology' => $r->typology->value, 'typology_label' => $r->typology->label(), 'description' => $r->description,
                'fee' => $this->vat->gross($r, $r->fee_cents), 'nonmember_fee' => $r->nonmember_fee_cents === null ? null : $this->vat->gross($r, $r->nonmember_fee_cents), 'max_slots' => $r->max_slots, 'guests_max' => $r->guests_max,
                'credit_cost' => $this->credits->enabled() ? $r->credit_cost : 0,
            ])->all());
    }

    public function slots(string $resourceId, string $date): array
    {
        $r = $this->resource($resourceId);
        if ($r->typology !== Typology::Hourly || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return [];
        }
        $now = ReservationService::now();
        $busy = $this->reservations->between($date.' 00:00:00', date('Y-m-d', (int) strtotime($date.' +1 day')).' 00:00:00', [$r->id]);
        $out = [];
        foreach (ResourceRules::daySlots($r->rules()) as $slot) {
            $s = $date.' '.$slot['start'].':00';
            $e = $date.' '.$slot['end'].':00';
            $past = $s < $now;
            $free = ! $past;
            foreach ($busy as $b) {
                if (ResourceRules::overlaps($s, $e, $b['starts_at'], $b['ends_at'])) {
                    $free = false;
                }
            }
            $out[] = ['start' => $slot['start'], 'end' => $slot['end'], 'free' => $free, 'past' => $past, 'price' => $this->vat->gross($r, ResourceRules::bandFee($r->rules(), $s))];
        }

        return $out;
    }

    public function dayFree(string $resourceId, string $date): bool
    {
        $r = $this->resource($resourceId);

        return $r->typology === Typology::Daily && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $date >= substr(ReservationService::now(), 0, 10)
            && $this->reservations->between($date.' 00:00:00', date('Y-m-d', (int) strtotime($date.' +1 day')).' 00:00:00', [$r->id]) === [];
    }

    public function book(string $resourceId, string $personId, array $in): string
    {
        $r = $this->resource($resourceId);
        $this->assertWithinLimits($personId);

        return $this->reservations->book($r->id, ['person_id' => $personId, 'date' => $in['date'], 'start' => $in['start'] ?? '', 'units' => $in['units'] ?? 1,
            'guests' => $in['guests'] ?? []], null, true)[0];
    }

    public function mine(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $now = ReservationService::now();
        $rows = Reservation::query()->whereIn('person_id', $personIds)->where('kind', 'booking')->where('status', 'booked')
            ->where(static fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now))->orderBy('starts_at')->limit(100)->get();
        $paid = $this->reservations->settled(array_values($rows->map(static fn (Reservation $x): string => $x->id)->all()));
        $names = Resource::query()->whereIn('id', $rows->pluck('resource_id'))->pluck('name', 'id')->all();
        $withQr = Resource::query()->whereIn('id', $rows->pluck('resource_id'))->where('entry_qr', true)->pluck('id')->all();

        return array_values($rows->map(static fn (Reservation $x): array => [
            'id' => $x->id, 'resource' => is_string($names[$x->resource_id] ?? null) ? $names[$x->resource_id] : '', 'starts_at' => $x->starts_at, 'ends_at' => $x->ends_at,
            'fee' => $x->fee_due_cents, 'paid' => $paid[$x->id] ?? 0, 'credits_paid' => $x->credits_paid, 'cancellable' => $x->starts_at > $now && ! isset($paid[$x->id]) && $x->ends_at !== null,
            'ticket' => in_array($x->resource_id, $withQr, true),
        ])->all());
    }

    public function ticket(string $reservationId, string $personId): array
    {
        $r = Reservation::query()->find($reservationId);
        $res = $r instanceof Reservation ? Resource::query()->find($r->resource_id) : null;
        if (! $r instanceof Reservation || ! $res instanceof Resource || $r->person_id !== $personId || $r->kind !== 'booking' || $r->status !== 'booked') {
            throw new ResourceError('Prenotazione non trovata.');
        }
        if (! $res->entry_qr) {
            throw new ResourceError('Per questa risorsa non c\'è il QR d\'ingresso.');
        }
        if (($r->ends_at ?? substr($r->starts_at, 0, 10).' 23:59:59') < ReservationService::now()) {
            throw new ResourceError('La prenotazione è finita.');
        }

        return ['resource' => $res->name, 'starts_at' => $r->starts_at, 'ends_at' => $r->ends_at, 'code' => ReservationTickets::code($r->id), 'svg' => ReservationTickets::svg($r->id)];
    }

    public function cancel(string $reservationId, string $personId): void
    {
        $x = Str::isUuid($reservationId) ? Reservation::query()->find($reservationId) : null;
        if ($x === null || $x->person_id !== $personId || $x->status !== 'booked' || $x->kind !== 'booking') {
            throw new ResourceError('Prenotazione non trovata.');
        }
        if ($x->starts_at <= ReservationService::now() || $x->ends_at === null) {
            throw new ResourceError('Questa prenotazione non si annulla più da qui: scrivi alla segreteria.');
        }
        if ($this->reservations->paid([$x->id]) !== []) {
            throw new ResourceError('La prenotazione è già pagata: per annullarla scrivi alla segreteria.');
        }
        $this->reservations->cancel($x->id);
    }

    public function payNewWithCredits(string $reservationId, string $personId): int
    {
        try {
            return $this->reservations->payWithCredits($reservationId, $personId);
        } catch (ResourceError $e) {
            // Il pagamento non è riuscito: la prenotazione appena fatta non resta in sospeso.
            $this->reservations->cancel($reservationId);

            throw $e;
        }
    }

    public function seasonal(string $personId): array
    {
        if (! $this->seasonalWeb()) {
            return [];
        }
        $now = ReservationService::now();
        $out = [];
        foreach (Resource::query()->whereNull('archived_at')->where('typology', Typology::Seasonal->value)->orderBy('name')->get() as $r) {
            $current = Reservation::query()->where('resource_id', $r->id)->where('status', 'booked')->where('starts_at', '<=', $now)
                ->where(static fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now))->get(['person_id']);
            $position = null;
            foreach ($this->reservations->waitlist($r->id) as $i => $w) {
                if ($w['person_id'] === $personId) {
                    $position = $i + 1;
                }
            }
            $out[] = [
                'id' => $r->id, 'name' => $r->name, 'description' => $r->description, 'fee' => $this->vat->gross($r, $r->fee_cents),
                'free' => $current->isEmpty(), 'holds' => $current->contains('person_id', $personId), 'position' => $position,
            ];
        }

        return $out;
    }

    public function waitlistJoin(string $resourceId, string $personId): string
    {
        $this->seasonalResource($resourceId);
        $mine = null;
        foreach ($this->seasonal($personId) as $s) {
            if ($s['id'] === $resourceId) {
                $mine = $s;
            }
        }
        if ($mine !== null && $mine['holds']) {
            throw new ResourceError('Hai già questa risorsa.');
        }
        if ($mine !== null && $mine['position'] !== null) {
            throw new ResourceError('Sei già in lista d\'attesa.');
        }
        $this->reservations->waitlistJoin($resourceId, $personId, null);

        return $mine !== null && $mine['free'] ? 'Richiesta inviata: la segreteria la valuta e ti avvisa.' : 'Sei in lista d\'attesa: la segreteria ti avvisa quando si libera.';
    }

    public function waitlistLeave(string $resourceId, string $personId): void
    {
        $this->seasonalResource($resourceId);
        $this->reservations->waitlistLeave($resourceId, $personId);
    }

    /** Le risorse stagionali si vedono in area soci solo se il pacchetto le ha in versione Web. */
    private function seasonalWeb(): bool
    {
        return $this->entitlements->for($this->context->require()->id)->limit(Package::Resources, Typology::Seasonal->value.'.web') === true;
    }

    private function seasonalResource(string $id): Resource
    {
        $r = Str::isUuid($id) ? Resource::query()->find($id) : null;
        if (! $this->seasonalWeb() || $r === null || $r->archived_at !== null || $r->typology !== Typology::Seasonal) {
            throw new ResourceError('Risorsa non disponibile.');
        }

        return $r;
    }

    /**
     * Il limite di chi prenota da solo (la segreteria non lo ha): un tetto di prenotazioni ancora da usare per persona,
     * in `config/saas.php` (`resources`). L'anticipo massimo è solo quello della risorsa (a zero: nessun limite).
     */
    private function assertWithinLimits(string $personId): void
    {
        $max = self::setting('saas.resources.member_max_active', 10);
        $now = ReservationService::now();
        $active = Reservation::query()->where('person_id', $personId)->where('kind', 'booking')->where('status', 'booked')
            ->where(static fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now))->count();
        if ($active >= $max) {
            throw new ResourceError("Hai già {$max} prenotazioni da usare: aspetta che passino o annullane una, oppure scrivi alla segreteria.");
        }
    }

    /** Un intero positivo dalla configurazione, altrimenti quello di base. */
    private static function setting(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    /** @return list<string> le tipologie che il pacchetto ha in versione Web (a ore e a giornata) */
    private function webTypologies(): array
    {
        $ent = $this->entitlements->for($this->context->require()->id);
        $out = [];
        foreach ([Typology::Hourly, Typology::Daily] as $t) {
            if ($ent->limit(Package::Resources, $t->value.'.web') === true) {
                $out[] = $t->value;
            }
        }

        return $out;
    }

    private function resource(string $id): Resource
    {
        $r = Str::isUuid($id) ? Resource::query()->find($id) : null;
        if ($r === null || $r->archived_at !== null || ! in_array($r->typology->value, $this->webTypologies(), true)) {
            throw new ResourceError('Risorsa non disponibile.');
        }

        return $r;
    }
}
