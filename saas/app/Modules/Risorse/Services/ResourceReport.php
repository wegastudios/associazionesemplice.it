<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Services;

use App\Modules\Attivita\Contracts\ActivityOccupancy;
use App\Modules\Risorse\Contracts\Typology;
use App\Modules\Risorse\Models\Reservation;
use App\Modules\Risorse\Models\Resource;

/**
 * Occupazione delle risorse in un periodo (dal plugin, Resources::occupancy e ResourcesReportPage). Per le risorse a ore:
 * minuti disponibili (giorni × orario di apertura), prenotati, occupati dalle attività, bloccati, e la percentuale
 * (prenotati + attività su disponibili). Per le altre: prenotazioni e, per le stagionali, chi la ha oggi. In tutte
 * l'incassato e la moneta interna delle prenotazioni che iniziano nel periodo.
 *
 * @phpstan-type OccupancyRow array{id: string, name: string, typology: string, typology_label: string, archived: bool, available: int, booked: int, bookings: int, activities: int, blocked: int, occupancy: int, cents: int, credits: int, holders: int}
 */
final readonly class ResourceReport
{
    public const MAX_DAYS = 366;

    public function __construct(
        private ReservationService $reservations,
        private ActivityOccupancy $occupancy,
    ) {}

    /** @return list<OccupancyRow> dal giorno $from al giorno $to compresi («Y-m-d») */
    public function occupancy(string $from, string $to): array
    {
        $start = $from.' 00:00:00';
        $end = date('Y-m-d', (int) strtotime($to.' +1 day')).' 00:00:00';
        $days = max(0, (int) round(((int) strtotime($end) - (int) strtotime($start)) / 86400));
        $now = ReservationService::now();
        $out = [];
        foreach (Resource::query()->orderBy('name')->get() as $res) {
            $row = ['id' => $res->id, 'name' => $res->name, 'typology' => $res->typology->value, 'typology_label' => $res->typology->label(), 'archived' => $res->archived_at !== null,
                'available' => 0, 'booked' => 0, 'bookings' => 0, 'activities' => 0, 'blocked' => 0, 'occupancy' => 0, 'cents' => 0, 'credits' => 0, 'holders' => 0];
            $rows = Reservation::query()->where('resource_id', $res->id)->where('status', 'booked')->where('starts_at', '<', $end)
                ->where(static fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $start))->get();
            $starting = [];
            foreach ($rows as $r) {
                if ($r->kind === 'booking' && $r->starts_at >= $start) {
                    $starting[] = $r->id;
                    $row['credits'] += $r->credits_paid;
                }
            }
            $row['cents'] = array_sum($this->reservations->paid($starting));
            if ($res->typology === Typology::Hourly) {
                $open = self::minutes($res->open_time);
                $close = self::minutes($res->close_time);
                $row['available'] = $open !== null && $close !== null && $close > $open ? $days * ($close - $open) : 0;
                foreach ($rows as $r) {
                    $m = self::overlap($r->starts_at, $r->ends_at, $start, $end);
                    if ($r->kind === 'block') {
                        $row['blocked'] += $m;
                    } else {
                        $row['booked'] += $m;
                        $row['bookings']++;
                    }
                }
                foreach ($this->occupancy->busy($res->id, $start, $end) as $w) {
                    $row['activities'] += self::overlap($w['from'], $w['to'], $start, $end);
                }
                $row['occupancy'] = $row['available'] > 0 ? (int) min(100, round(100 * ($row['booked'] + $row['activities']) / $row['available'])) : 0;
            } else {
                foreach ($rows as $r) {
                    if ($r->kind === 'booking') {
                        $row['bookings']++;
                        if ($res->typology === Typology::Seasonal && $r->starts_at <= $now && ($r->ends_at === null || $r->ends_at > $now)) {
                            $row['holders']++;
                        }
                    }
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /** Minuti in comune tra [$a, $b) e [$lo, $hi); senza fine, fino a $hi. */
    public static function overlap(string $a, ?string $b, string $lo, string $hi): int
    {
        $s = max((int) strtotime($a), (int) strtotime($lo));
        $e = min($b === null ? (int) strtotime($hi) : (int) strtotime($b), (int) strtotime($hi));

        return $e > $s ? intdiv($e - $s, 60) : 0;
    }

    private static function minutes(?string $hm): ?int
    {
        return $hm !== null && preg_match('/^(\d{2}):(\d{2})/', $hm, $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : null;
    }
}
