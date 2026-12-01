<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Le approvazioni delle discrepanze di fine anno (dal plugin, Discrepancies, passo E9c): una discrepanza approvata a mano
 * con una nota si porta al nuovo anno e non fa più avvisi né ferma la chiusura, ma solo finché resta com'è (stesso tipo,
 * stessa voce, stesso importo). Togliere l'approvazione lascia la riga, con la data.
 *
 * @phpstan-type Approval array{id: string, kind: string, ref: string, cents: int, fiscal_year: int, note: string, approved_at: string}
 */
final readonly class Approvals
{
    public const LABELS = [
        'fund' => 'fondo accantonato non documentato',
        'expense' => 'spesa documentata non rimborsata',
        'credit' => 'volontario in credito',
        'recon_uncovered' => 'rimborsi senza documentazione a copertura',
        'recon_unpaid' => 'spese documentate oltre i rimborsi ricevuti',
        'unattached' => 'spesa con beneficiario non attribuita a nessun fondo',
    ];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
    ) {}

    /**
     * Le approvazioni valide, per «tipo:voce».
     *
     * @return array<string, Approval>
     */
    public function all(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.discrepancy_approvals')->whereNull('revoked_at')->get(['id', 'kind', 'ref', 'cents', 'fiscal_year', 'note', 'approved_at']) as $r) {
            $v = Row::of($r);
            $a = ['id' => Row::text($v, 'id'), 'kind' => Row::text($v, 'kind'), 'ref' => Row::text($v, 'ref'), 'cents' => Row::int($v, 'cents'),
                'fiscal_year' => Row::int($v, 'fiscal_year'), 'note' => Row::text($v, 'note'), 'approved_at' => Row::text($v, 'approved_at')];
            $out[$a['kind'].':'.$a['ref']] = $a;
        }

        return $out;
    }

    public function isApproved(string $kind, string $ref, int $cents): bool
    {
        return $this->connection()->table('app.discrepancy_approvals')->whereNull('revoked_at')->where('kind', $kind)->where('ref', $ref)->where('cents', $cents)->exists();
    }

    /** Scrive l'approvazione (chi la chiama ha già controllato che la discrepanza c'è, con quell'importo). */
    public function store(string $kind, string $ref, int $cents, string $note, int $year): void
    {
        $this->connection()->transaction(function () use ($kind, $ref, $cents, $note, $year): void {
            $this->connection()->table('app.discrepancy_approvals')->whereNull('revoked_at')->where('kind', $kind)->where('ref', $ref)
                ->update(['revoked_at' => now(), 'revoked_by' => $this->userId()]);
            $id = Str::uuid7()->toString();
            $this->connection()->table('app.discrepancy_approvals')->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'kind' => $kind, 'ref' => $ref,
                'cents' => $cents, 'fiscal_year' => $year, 'note' => mb_substr(trim($note), 0, 255), 'approved_by' => $this->userId()]);
            $this->audit->record('discrepancy.approved', 'app.discrepancy_approvals', $id, ['kind' => $kind, 'ref' => $ref, 'cents' => $cents, 'year' => $year]);
        });
    }

    public function revoke(string $id): void
    {
        $n = $this->connection()->table('app.discrepancy_approvals')->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by' => $this->userId()]);
        if ($n === 0) {
            throw new LedgerError('Approvazione non trovata.');
        }
        $this->audit->record('discrepancy.revoked', 'app.discrepancy_approvals', $id);
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) ? $id : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
