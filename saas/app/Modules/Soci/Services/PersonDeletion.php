<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\VolunteerRefunds;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use App\Modules\Soci\Models\MedicalCertificate;
use App\Modules\Soci\Models\Person;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Elimina persona» = la rende anonima (dal plugin: PeopleService::delete, Privacy::anonymize, ProData::purge_person;
 * decisione del titolare del 1/12/2026). Nome, contatti, dati personali e accessi si cancellano e la scheda esce dagli
 * elenchi; movimenti, ricevute e libri degli anni chiusi restano, senza il nome. Tutto in una sola transazione: i moduli
 * fanno la loro parte ascoltando {@see PersonDeleted}; i blocchi li dicono con {@see PersonDeletionCheck}.
 *
 * Il cognome diventa «anonimizzata #» con le ultime 8 cifre dell'identificativo della scheda: stabile, diverso per ogni
 * persona (la parte finale dell'identificativo è casuale) e senza nessun dato della persona. Tessera e matricola si
 * azzerano, quindi non possono servire.
 */
final readonly class PersonDeletion
{
    public const DELETED = 'Persona eliminata: i dati personali sono cancellati, i movimenti restano senza il nome.';

    public const GUESTS = 'Il socio ha degli ospiti collegati: eliminali o spostali prima.';

    public const OPERATOR = 'È collegata a un accesso al gestionale: togli prima il collegamento.';

    /** Persone eliminate ma non ancora anonime che la rete di sicurezza notturna sistema ogni notte, al massimo. */
    public const NIGHTLY_LIMIT = 50;

    public function __construct(
        private Container $app,
        private CertificateService $certificates,
        private MemberBookSnapshots $snapshots,
        private VolunteerRefunds $refunds,
        private Ledger $ledger,
        private AuditLog $audit,
        private Dispatcher $events,
        private Features $features,
    ) {}

    /** Interruttore per l'associazione corrente (Feature::PersonDelete). */
    public function enabled(): bool
    {
        return $this->features->enabled(Feature::PersonDelete);
    }

    /** @return list<string> perché la persona non si può eliminare ora (vuoto = si può), con i testi del plugin */
    public function blockers(Person $person): array
    {
        $out = [];
        if (Person::query()->where('host_person_id', $person->id)->whereNull('anonymized_at')->exists()) {
            $out[] = self::GUESTS;
        }
        if ($person->user_id !== null) {
            $out[] = self::OPERATOR;
        }
        foreach ($this->app->tagged(PersonDeletionCheck::TAG) as $check) {
            if ($check instanceof PersonDeletionCheck) {
                array_push($out, ...$check->blockers($person->id));
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Elimina (anonimizza) la persona. Restituisce il messaggio per chi l'ha fatto, con le note del plugin.
     *
     * @throws PeopleError
     */
    public function delete(string $personId): string
    {
        $person = Str::isUuid($personId) ? Person::query()->find($personId) : null;
        if (! $person instanceof Person) {
            throw new PeopleError(['Persona non trovata.']);
        }
        if ($person->anonymized_at !== null) {
            throw new PeopleError(['È già stata resa anonima.']);
        }
        $blocks = $this->blockers($person);
        if ($blocks !== []) {
            throw new PeopleError($blocks);
        }
        // Prima di azzerare la matricola: in quanti libri degli anni chiusi resta.
        $books = $person->matricola !== null ? $this->snapshots->countWithMatricola($person->matricola) : 0;
        $locked = $this->ledger->lockedDescriptionsOf($person->id);

        $purged = $person->getConnection()->transaction(function () use ($person): array {
            $purged = $this->anonymize($person);
            $this->audit->record('person.deleted', 'app.people', $person->id, ['type' => $person->type->value]);

            return $purged;
        });

        return self::DELETED
            .($purged['certs'] > 0 ? ' Certificati medici cancellati.' : '')
            .self::booksNote($books)
            .self::descriptionsNote($locked['closed'], $locked['receipts']);
    }

    /**
     * Rete di sicurezza notturna (dal plugin, Privacy::anonymize_deleted_job): le persone eliminate ma non ancora anonime
     * (un errore, un'importazione) si anonimizzano, 50 per notte, senza i blocchi: sono già fuori dagli elenchi.
     * Restituisce quante.
     */
    public function anonymizeDeleted(int $limit = self::NIGHTLY_LIMIT): int
    {
        $n = 0;
        foreach (Person::onlyTrashed()->whereNull('anonymized_at')->orderBy('id')->limit($limit)->get() as $person) {
            try {
                $person->getConnection()->transaction(function () use ($person): void {
                    $this->anonymize($person);
                    $this->audit->record('person.anonymized', 'app.people', $person->id, ['type' => $person->type->value]);
                });
                $n++;
            } catch (Throwable $e) {
                report($e);
                // Senza il motivo: potrebbe contenere dati. Si riprova la notte dopo.
                $this->audit->record('person.anonymize_failed', 'app.people', $person->id, []);
            }
        }

        return $n;
    }

    /**
     * Dentro la transazione: scheda anonima, legami tolti, certificati e giustificativi cancellati, poi gli altri moduli.
     *
     * @return array{certs: int, refunds: int}
     */
    private function anonymize(Person $person): array
    {
        // Prima gli altri moduli, con la scheda ancora negli elenchi (per esempio la situazione dei corsi, da cui si
        // calcola quanto resta a favore): tutto è nella stessa transazione, quindi si annulla insieme.
        $this->events->dispatch(new PersonDeleted($person->id, $person->fullName()));
        // Il nome nelle descrizioni dei movimenti degli anni aperti (suoi e di altre persone), finché la scheda lo ha ancora.
        $this->ledger->anonymizeDescriptions($person->id, $person->first_name, $person->last_name);

        Person::withoutAudit(static function () use ($person): void {
            $person->forceFill([
                'first_name' => 'Persona', 'last_name' => 'anonimizzata #'.substr(str_replace('-', '', $person->id), -8),
                'email' => null, 'phone' => null, 'tax_code' => null, 'birth_date' => null, 'birth_place' => null, 'address' => null, 'iban' => null, 'notes' => null,
                'card_number' => null, 'matricola' => null, 'user_id' => null, 'host_person_id' => null, 'left_reason' => null, 'privacy_consent_at' => null,
                'import_id' => null, 'no_booking_by_others' => true, 'anonymized_at' => now(), 'deleted_at' => $person->deleted_at ?? now(),
            ])->save();
        });

        $connection = $person->getConnection();
        $connection->table('app.guardians')->where('person_id', $person->id)->orWhere('guardian_person_id', $person->id)->delete();

        $certs = 0;
        foreach (MedicalCertificate::query()->where('person_id', $person->id)->lockForUpdate()->get() as $cert) {
            $this->certificates->purge($cert, MedicalCertificate::PURGE_PERSON);
            $certs++;
        }
        $refunds = $this->refunds->forgetPerson($person->id);

        if ($certs > 0 || $refunds > 0) {
            $this->audit->record('person.sensitive_purged', 'app.people', $person->id, ['certs' => $certs, 'refunds' => $refunds]);
        }

        return ['certs' => $certs, 'refunds' => $refunds];
    }

    /** Dal plugin (Privacy::closed_books_note): il libro soci degli anni chiusi resta, per legge. */
    private static function booksNote(int $n): string
    {
        return $n === 0 ? '' : ' Attenzione: i dati del libro soci (nome, codice fiscale, nascita, residenza, date) restano nei libri degli anni fiscali già chiusi ('
            .$n.($n === 1 ? ' libro' : ' libri').'), perché la legge chiede di conservarli: non si eliminano né si rendono anonimi.';
    }

    /**
     * Dal plugin (Privacy::closed_descriptions_note): le descrizioni che l'eliminazione non ha potuto cambiare, negli anni
     * fiscali chiusi e, nel gestionale, anche negli anni aperti quando il movimento ha una ricevuta emessa (la ricevuta si
     * costruisce dalle descrizioni e non cambia).
     */
    private static function descriptionsNote(int $closed, int $receipts): string
    {
        $n = $closed + $receipts;
        if ($n === 0) {
            return '';
        }
        $where = match (true) {
            $receipts === 0 => 'di anni fiscali già chiusi',
            $closed === 0 => 'con ricevuta emessa',
            default => 'di anni fiscali già chiusi o con ricevuta emessa',
        };

        return ' Attenzione: '.$n.($n === 1 ? ' movimento ' : ' movimenti ').$where.($n === 1 ? ' ha' : ' hanno')
            .' una descrizione che non si può più modificare: se contiene il nome della persona, resta.'
            .($closed > 0 ? ' Per toglierlo devi riaprire l\'anno fiscale.' : '');
    }
}
