<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Audit\Log\ChainedAuditLog;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Registro delle azioni consultabile (dall'AuditPage del plugin): chi ha fatto cosa e quando, le più recenti per prime,
 * con il filtro per tipo di azione. Nel registro non ci sono valori personali: solo chi, cosa, su quale scheda e quali campi.
 */
final readonly class AuditLogController
{
    /** Gruppi del filtro: prefisso dell'azione => nome. */
    public const TYPES = [
        'person.' => 'Persone', 'member.' => 'Libro soci', 'membership.' => 'Tessere', 'medical.' => 'Certificati medici', 'activity.' => 'Attività', 'enrollment.' => 'Iscrizioni ai corsi',
        'booking.' => 'Prenotazioni', 'waitlist.' => 'Liste d\'attesa', 'transaction.' => 'Movimenti', 'ledger.' => 'Prima nota', 'receipt.' => 'Ricevute', 'refund.' => 'Rimborsi',
        'fund.' => 'Fondi', 'fiscal_year.' => 'Anni fiscali', 'payment.' => 'Pagamenti online', 'credits.' => 'Moneta interna', 'assembly.' => 'Assemblee', 'minutes.' => 'Verbali',
        'privacy.' => 'Privacy', 'staff.' => 'Operatori e permessi', 'two_factor.' => 'Verifica in due passaggi', 'auth.' => 'Accessi', 'addon.' => 'Add-on',
    ];

    private const PER_PAGE = 100;

    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function __invoke(Request $request): Response
    {
        $type = $request->string('tipo')->toString();
        $type = array_key_exists($type, self::TYPES) ? $type : '';
        $before = $request->integer('prima');
        $q = $this->db->connection($this->context->require()->connection)->table('audit.log')->orderByDesc('seq')->limit(self::PER_PAGE + 1);
        if ($type !== '') {
            $q->where('action', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $type).'%');
        }
        if ($before > 0) {
            $q->where('seq', '<', $before);
        }
        $rows = $q->get(['seq', 'occurred_at', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'details']);
        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        $users = array_values(array_filter($rows->where('actor_type', 'user')->pluck('actor_id')->unique()->all(), 'is_string'));
        $names = $users === [] ? [] : $this->db->connection('pgsql')->table('core.users')->whereIn('id', $users)->pluck('name', 'id')->all();
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $last = 0;
        $out = [];
        foreach ($rows as $r) {
            $last = (int) $s($r->seq ?? 0);
            $actor = $s($r->actor_type ?? '');
            $out[] = [
                'seq' => $last,
                'at' => ChainedAuditLog::actionTime($r->occurred_at ?? null, $r->details ?? null),
                'who' => match ($actor) {
                    'user' => $s($names[$s($r->actor_id ?? '')] ?? 'operatore non più presente'),
                    'member' => 'socio dall\'area soci',
                    default => 'sistema',
                },
                'action' => $s($r->action ?? ''),
                'subject' => trim($s($r->subject_type ?? '').' '.$s($r->subject_id ?? '')),
                'details' => self::details($r->details ?? null),
            ];
        }

        return Inertia::render('Registro/Elenco', [
            'rows' => $out,
            'type' => $type,
            'types' => array_map(static fn (string $k, string $v): array => ['value' => $k, 'label' => $v], array_keys(self::TYPES), self::TYPES),
            'next' => $more ? $last : null,
        ]);
    }

    /** I dettagli in breve, come il plugin: «campo: valore» separati da un punto. */
    private static function details(mixed $json): string
    {
        $d = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($d)) {
            return '';
        }
        unset($d[ChainedAuditLog::ACTION_AT]);
        $out = [];
        foreach ($d as $k => $v) {
            $out[] = $k.': '.(is_array($v) ? implode(' → ', array_map(static fn (mixed $x): string => is_scalar($x) ? (string) $x : (json_encode($x) ?: ''), $v)) : (is_scalar($v) ? (string) $v : ''));
        }

        return implode(' · ', $out);
    }
}
