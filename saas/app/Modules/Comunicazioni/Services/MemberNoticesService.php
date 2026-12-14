<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Contracts\MemberNotices;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/** Vedi MemberNotices. */
final readonly class MemberNoticesService implements MemberNotices
{
    private const AUDIENCES = [BroadcastService::ENROLLED, BroadcastService::BOOKED];

    public function __construct(
        private AddOns $addOns,
        private OrgContext $context,
        private DatabaseManager $db,
        private ActivityParticipants $participants,
        private BroadcastService $broadcasts,
    ) {}

    public function enabled(): bool
    {
        return $this->addOns->enabled(Feature::Communications, $this->context->require()->id);
    }

    public function board(array $personIds, int $limit = 20): array
    {
        if ($personIds === [] || ! $this->enabled()) {
            return [];
        }
        $rows = $this->db->connection($this->context->require()->connection)->table('app.broadcasts as b')
            ->whereIn('b.audience', self::AUDIENCES)->where('b.created_at', '>=', now()->subDays(self::BOARD_DAYS))
            ->whereExists(static fn (Builder $q) => $q->from('app.broadcast_recipients as r')->whereColumn('r.broadcast_id', 'b.id')->whereIn('r.person_id', $personIds))
            ->orderByDesc('b.created_at')->limit($limit)->get(['b.id', 'b.subject', 'b.body', 'b.created_at']);
        $out = [];
        foreach ($rows as $r) {
            if (is_string($r->id ?? null) && is_string($r->subject ?? null) && is_string($r->body ?? null) && is_string($r->created_at ?? null)) {
                // Il nome nel testo è quello di ciascun destinatario solo nell'email: in bacheca si toglie il segnaposto.
                $out[] = ['id' => $r->id, 'subject' => $r->subject, 'body' => trim(str_replace('{nome}', '', $r->body)), 'date' => date('d/m/Y', (int) strtotime($r->created_at))];
            }
        }

        return $out;
    }

    public function leading(string $personId): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return array_map(static fn (array $a): array => ['id' => $a['id'], 'name' => $a['name']], $this->participants->ledBy($personId));
    }

    public function sendAsLeader(string $personId, string $activityId, string $subject, string $body): int
    {
        $activity = null;
        foreach ($this->enabled() ? $this->participants->ledBy($personId) : [] as $a) {
            if ($a['id'] === $activityId) {
                $activity = $a;
            }
        }
        if ($activity === null) {
            throw new BroadcastError('Puoi scrivere solo agli iscritti delle attività di cui sei referente.');
        }
        $subject = trim($subject);
        $body = trim($body);
        if (mb_strlen($subject) > self::MAX_SUBJECT - 20 || mb_strlen($body) > self::MAX_BODY) {
            throw new BroadcastError('Avviso troppo lungo: titolo fino a '.(self::MAX_SUBJECT - 20).' caratteri, testo fino a '.self::MAX_BODY.'.');
        }
        // Indirizzi web e IBAN sono il modo più comune per dirottare i pagamenti dei soci: un volontario non li può mettere.
        if (preg_match('~https?://|www\.|\b[a-z0-9-]+\.(it|com|net|org|eu|info|me|io)\b|\b[A-Z]{2}\d{2}[A-Z0-9 .-]{11,}~i', $subject."\n".$body) === 1) {
            throw new BroadcastError('Negli avvisi non si possono inserire indirizzi web né coordinate bancarie. Per i pagamenti rimanda i soci all\'area soci o alla segreteria.');
        }
        if (Broadcast::query()->where('audience_ref', $activityId)->where('created_at', '>=', now()->subDay())->count() >= self::MAX_PER_DAY) {
            throw new BroadcastError('Per questa attività sono già stati inviati '.self::MAX_PER_DAY.' avvisi nelle ultime 24 ore: riprova più tardi.');
        }
        $title = mb_substr($activity['name'].': '.$subject, 0, self::MAX_SUBJECT);
        $id = $this->broadcasts->create($subject === '' ? '' : $title, $body === '' ? '' : $body."\n\n— Avviso del referente per «".$activity['name'].'». Per rispondere scrivi alla segreteria.',
            $activity['kind'] === 'course' ? BroadcastService::ENROLLED : BroadcastService::BOOKED, $activityId);

        return (int) (Broadcast::query()->find($id)->total ?? 0);
    }
}
