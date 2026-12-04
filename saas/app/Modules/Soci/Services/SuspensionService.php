<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\MemberSuspended;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Contracts\Suspensions;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\SocialYear;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Event;

/**
 * Sospensione dei soci (decisione del titolare del 4/12/2026; regola in docs/SOCI_SOSPENSIONE.md, da far controllare ai consulenti per la parte contabile). Spenta con SAAS_MEMBER_SUSPENSION.
 * - A mano, come il plugin: «Sospendi» e «Riattiva» sulla scheda (non fondatori né ospiti; chi è uscito non si riattiva).
 * - Da sola, una volta per anno fiscale finito E. Sia L l'ultimo anno con la tessera valida (prima di E), per i soci senza tessera E:
 *   E = L+1 (l'anno in attesa di rinnovo) e nessuna presenza a lezione in E → sospeso; con presenze deve la quota E e
 *   aspetta un altro anno. E ≥ L+2 → sospeso. Chi non ha mai avuto una tessera non si tocca.
 *   La data è l'ultimo giorno di E (per competenza); la contabilità chiude il credito della quota non pagata (evento MemberSuspended).
 */
final readonly class SuspensionService implements Suspensions
{
    /** L'ultimo anno fiscale finito già controllato (etichetta della tessera). */
    public const CHECKED = 'soci.suspension_checked_year';

    public function __construct(
        private MembershipService $memberships,
        private ActivityParticipants $participants,
        private Features $features,
        private OrgSettings $settings,
        private AuditLog $audit,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::MemberSuspension);
    }

    public function isSuspended(string $personId): bool
    {
        return $this->enabled() && Person::query()->whereKey($personId)->whereNotNull('suspended_at')->exists();
    }

    /** @throws PeopleError */
    public function suspend(string $personId): void
    {
        $p = $this->suspendable($personId);
        if ($p->suspended_at !== null) {
            throw new PeopleError(['Il socio è già sospeso.']);
        }
        $p->forceFill(['suspended_at' => now()])->save();
        $this->audit->record('person.suspended', 'app.people', $p->id);
    }

    /** @throws PeopleError */
    public function reactivate(string $personId): void
    {
        $p = Person::query()->find($personId) ?? throw new PeopleError(['Persona non trovata.']);
        if ($p->left_on !== null) {
            throw new PeopleError(['Ha lasciato l\'associazione: per riammetterla togli prima l\'uscita.']);
        }
        $p->forceFill(['suspended_at' => null])->save();
        $this->audit->record('person.reactivated', 'app.people', $p->id);
    }

    /**
     * La sospensione automatica dell'ultimo anno fiscale finito, una volta sola per anno.
     *
     * @return int soci sospesi
     */
    public function autoSuspend(?string $today = null): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $e = $this->memberships->membershipYear($today ?? now('Europe/Rome')->toDateString())->previous();
        if ($this->settings->get(self::CHECKED) === $e->label()) {
            return 0;
        }
        $from = $e->start()->format('Y-m-d');
        $to = $e->end()->format('Y-m-d');
        $justBefore = $e->previous()->label(); // ultima tessera nell'anno prima: E è l'anno in attesa di rinnovo
        $present = array_flip($this->participants->presentIds($from, $to));
        // Ultima tessera valida prima di E, per persona.
        $last = [];
        foreach ($this->connection()->table('app.valid_memberships')->where('valid_to', '<', $from)->groupBy('person_id')
            ->selectRaw('person_id, max(valid_to) AS last_to')->get() as $r) {
            if (is_string($r->person_id ?? null) && is_string($r->last_to ?? null)) {
                $last[$r->person_id] = substr($r->last_to, 0, 10);
            }
        }
        $n = 0;
        $people = Person::query()->whereIn('id', array_keys($last))->whereNull('left_on')->whereNull('anonymized_at')->whereNull('suspended_at')->get();
        foreach ($people as $p) {
            if (! $p->type->isMember() || $p->type->isAutoRenewed() || $this->memberships->holds($p->id, $e->label())) {
                continue;
            }
            $lastYear = SocialYear::forDate($last[$p->id], $this->memberships->startMonth())->label();
            if ($lastYear === $justBefore && isset($present[$p->id])) {
                continue; // deve la quota di E: aspetta ancora un anno
            }
            $p->forceFill(['suspended_at' => $to.' 23:59:59'])->save();
            $this->audit->record('person.suspended_auto', 'app.people', $p->id, ['year' => $e->label(), 'last_membership' => $lastYear]);
            Event::dispatch(new MemberSuspended($p->id, $to));
            $n++;
        }
        $this->settings->set(self::CHECKED, $e->label());

        return $n;
    }

    /** @throws PeopleError */
    private function suspendable(string $personId): Person
    {
        $p = Person::query()->find($personId) ?? throw new PeopleError(['Persona non trovata.']);
        if (! $p->type->isMember() || $p->type->isAutoRenewed()) {
            throw new PeopleError(['Si possono sospendere solo i soci (non i fondatori né gli ospiti).']);
        }
        if ($p->left_on !== null) {
            throw new PeopleError(['Ha lasciato l\'associazione.']);
        }

        return $p;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
