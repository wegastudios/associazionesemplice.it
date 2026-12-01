<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Soci\Models\MedicalCertificate;
use App\Modules\Soci\Models\Person;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Quanto si conserva un certificato medico (dal plugin, CertificateRetention; regole approvate da Audit il 1/12/2026):
 *  - sostituito: un certificato più recente della stessa persona, già iniziato, lo sostituisce; il vecchio si cancella
 *    30 giorni dopo l'inizio del nuovo;
 *  - scaduto senza seguito: si cancella N mesi dopo la scadenza (impostazione «Certificati scaduti», di partenza 12).
 *    Il plugin aspetta anche che la persona non sia più iscritta ad attività che chiedono il certificato: il gestionale
 *    quelle attività non le ha ancora, quindi vale solo la data (da riprendere quando arriveranno);
 *  - persona eliminata: subito ({@see PersonDeletion}).
 * Trenta giorni prima la pagina dei certificati li elenca; «Tienilo ancora 12 mesi» salva keep_until sulla riga.
 * Il registro delle azioni ricorda solo il certificato e il perché, mai tipo, date o medico.
 *
 * @phpstan-type Candidate array{id: string, person_id: string, expires_on: string, reason: string, due: string}
 */
final readonly class CertificateRetention
{
    public const REPLACED_DAYS = 30;

    public const NOTICE_DAYS = 30;

    /** «Tienilo ancora»: mesi fissi, come il plugin. */
    public const KEEP_FOR_MONTHS = 12;

    public function __construct(private CertificateService $certificates, private AuditLog $audit, private Features $features) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::PersonDelete);
    }

    /**
     * Certificati che si cancellano entro $ahead giorni da $today (0 = da cancellare oggi), dal primo che scade.
     *
     * @return array<string, Candidate> per id
     */
    public function candidates(string $today, int $ahead = 0): array
    {
        $limit = self::addDays($today, $ahead);
        $months = $this->certificates->keepMonths();
        $out = [];

        // Sostituiti: il più vecchio, quando uno più recente della stessa persona è già iniziato.
        foreach ($this->connection()->select(
            'SELECT c.id, c.person_id, c.expires_on::text AS expires_on, min(n.issued_on)::text AS newer_from
               FROM app.medical_certs c
               JOIN app.medical_certs n ON n.person_id = c.person_id AND n.id <> c.id AND n.deleted_at IS NULL AND n.expires_on > c.expires_on AND n.issued_on <= ?
              WHERE c.deleted_at IS NULL
              GROUP BY c.id, c.person_id, c.expires_on',
            [$today],
        ) as $r) {
            $row = self::row($r);
            $due = self::addDays($row['newer_from'], self::REPLACED_DAYS);
            if ($row['id'] !== '' && $due <= $limit) {
                $out[$row['id']] = ['id' => $row['id'], 'person_id' => $row['person_id'], 'expires_on' => $row['expires_on'], 'reason' => MedicalCertificate::PURGE_REPLACED, 'due' => $due];
            }
        }

        // Scaduti senza seguito: N mesi dopo la scadenza (a fine mese il giorno si ferma all'ultimo del mese).
        foreach ($this->connection()->select(
            'SELECT x.id, x.person_id, x.expires_on::text AS expires_on, x.due::text AS due
               FROM (SELECT c.id, c.person_id, c.expires_on, (c.expires_on + make_interval(months => ?))::date AS due
                       FROM app.medical_certs c
                      WHERE c.deleted_at IS NULL
                        AND NOT EXISTS (SELECT 1 FROM app.medical_certs n WHERE n.person_id = c.person_id AND n.id <> c.id AND n.deleted_at IS NULL AND n.expires_on > c.expires_on)) x
              WHERE x.due <= ?',
            [$months, $limit],
        ) as $r) {
            $row = self::row($r);
            if ($row['id'] === '' || isset($out[$row['id']])) {
                continue;
            }
            $out[$row['id']] = ['id' => $row['id'], 'person_id' => $row['person_id'], 'expires_on' => $row['expires_on'], 'reason' => MedicalCertificate::PURGE_EXPIRED, 'due' => $row['due']];
        }

        // «Tienilo ancora 12 mesi»: fino a quella data non si cancella.
        if ($out !== []) {
            $kept = MedicalCertificate::query()->whereIn('id', array_keys($out))->whereNotNull('keep_until')->toBase()->pluck('keep_until', 'id');
            foreach ($kept as $id => $until) {
                $until = is_string($until) ? substr($until, 0, 10) : '';
                $id = is_string($id) ? $id : '';
                if ($until === '' || ! isset($out[$id]) || $until <= $out[$id]['due']) {
                    continue;
                }
                if ($until > $limit) {
                    unset($out[$id]);

                    continue;
                }
                $out[$id]['due'] = $until;
            }
        }

        uasort($out, static fn (array $a, array $b): int => [$a['due'], $a['id']] <=> [$b['due'], $b['id']]);

        return $out;
    }

    /**
     * L'avviso in cima alla pagina dei certificati: quelli che si cancellano entro 30 giorni, con nome e tipo. Il tipo è
     * un dato sanitario: aprirlo finisce nel registro come ogni lettura.
     *
     * @return list<array{id: string, person: string, kind: string, expires_on: string, reason: string, reason_label: string, due: string}>
     */
    public function notice(string $today): array
    {
        $list = $this->candidates($today, self::NOTICE_DAYS);
        if ($list === []) {
            return [];
        }
        $certs = MedicalCertificate::query()->whereIn('id', array_keys($list))->get()->keyBy('id');
        $people = Person::query()->whereIn('id', array_values(array_unique(array_column($list, 'person_id'))))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $out = [];
        foreach ($list as $id => $c) {
            $cert = $certs->get($id);
            $person = $people->get($c['person_id']);
            $out[] = [
                'id' => $c['id'],
                'person' => $person instanceof Person ? trim($person->last_name.' '.$person->first_name) : '—',
                'kind' => $cert instanceof MedicalCertificate ? $cert->kindLabel() : '',
                'expires_on' => self::italian($c['expires_on']),
                'reason' => $c['reason'],
                'reason_label' => $c['reason'] === MedicalCertificate::PURGE_REPLACED ? 'C\'è un certificato più recente' : 'Scaduto e non più richiesto',
                'due' => self::italian($c['due']),
            ];
        }

        return $out;
    }

    /** Lavoro notturno: cancella i certificati arrivati al loro giorno (traccia vuota). @return int quanti */
    public function purge(string $today): int
    {
        $n = 0;
        foreach ($this->candidates($today) as $id => $c) {
            $this->connection()->transaction(function () use ($id, $c, &$n): void {
                $cert = MedicalCertificate::query()->lockForUpdate()->find($id);
                if (! $cert instanceof MedicalCertificate) {
                    return;
                }
                $this->certificates->purge($cert, $c['reason']);
                $this->audit->record('medical.purged', 'app.medical_certs', $id, ['reason' => $c['reason']]);
                $n++;
            });
        }

        return $n;
    }

    /** «Tienilo ancora 12 mesi»: la cancellazione si rimanda. Restituisce la data fino alla quale resta (Y-m-d). */
    public function keep(string $id, string $today): string
    {
        $cert = MedicalCertificate::query()->findOrFail($id);
        $until = self::addMonths($today, self::KEEP_FOR_MONTHS);
        MedicalCertificate::withoutAudit(static fn () => $cert->forceFill(['keep_until' => $until])->save());
        $this->audit->record('medical.kept', 'app.medical_certs', $cert->id, ['until' => $until]);

        return $until;
    }

    /** @return array{id: string, person_id: string, expires_on: string, newer_from: string, due: string} */
    private static function row(mixed $r): array
    {
        $v = is_object($r) ? get_object_vars($r) : [];
        $s = static fn (string $k): string => is_string($v[$k] ?? null) ? substr($v[$k], 0, $k === 'id' || $k === 'person_id' ? null : 10) : '';

        return ['id' => $s('id'), 'person_id' => $s('person_id'), 'expires_on' => $s('expires_on'), 'newer_from' => $s('newer_from'), 'due' => $s('due')];
    }

    private static function addDays(string $ymd, int $days): string
    {
        return (new DateTimeImmutable($ymd))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    private static function addMonths(string $ymd, int $months): string
    {
        return (new DateTimeImmutable($ymd))->modify('+'.$months.' months')->format('Y-m-d');
    }

    private static function italian(string $ymd): string
    {
        return (new DateTimeImmutable($ymd))->format('d/m/Y');
    }

    private function connection(): ConnectionInterface
    {
        return (new MedicalCertificate)->getConnection();
    }
}
