<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Persona eliminata, dentro la stessa transazione dell'eliminazione: le richieste di iscrizione ai corsi ancora in attesa
 * (sue o fatte da lei per altri) si chiudono come rifiutate, senza email; chi pagava i mesi di un'altra persona non li paga
 * più (enrollments.paid_by torna vuoto e da lì paga la persona iscritta); le sue richieste di posto dal sito si cancellano;
 * non fa più parte dello staff degli eventi.
 * Le richieste di iscrizione già decise restano come storico;
 * incassi e ricevute non cambiano.
 */
final readonly class ForgetDeletedPerson
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private AuditLog $audit) {}

    public function handle(PersonDeleted $event): void
    {
        $id = $event->personId;
        $requests = $this->connection()->table('app.enrollment_requests')->where('status', 'waiting')
            ->where(static function (Builder $q) use ($id): void {
                $q->where('person_id', $id)->orWhere('booked_by', $id);
            })
            ->update(['status' => 'rejected', 'decided_at' => now(), 'decided_by' => null]);
        $payer = $this->connection()->table('app.enrollments')->where('paid_by', $id)
            ->update(['paid_by' => null, 'paid_by_until' => null, 'updated_at' => now()]);

        // Richieste di posto dal sito della persona: contengono i dati del modulo, si cancellano subito.
        $site = $this->connection()->table('app.public_requests')->where('person_id', $id)->delete();
        // Posto chiesto da un'altra persona dal sito: si toglie il legame con la richiesta (i dati del modulo non ci sono già più).
        $this->connection()->table('app.public_request_people')->where('person_id', $id)->delete();
        // Staff degli eventi: chi è stato eliminato non gestisce più nulla dall'area soci.
        $staff = $this->connection()->table('app.activity_staff')->where('person_id', $id)->delete();

        if ($requests > 0 || $payer > 0 || $site > 0 || $staff > 0) {
            $this->audit->record('person.course_links_closed', 'app.people', $id, ['requests' => $requests, 'payer' => $payer] + ($site > 0 ? ['site_requests' => $site] : []) + ($staff > 0 ? ['event_staff' => $staff] : []));
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
