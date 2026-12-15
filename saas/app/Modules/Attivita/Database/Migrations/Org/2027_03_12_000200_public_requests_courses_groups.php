<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Richieste dal sito di chi non è socio, seconda parte (dal plugin, EventRequests): iscrizione ai corsi e richiesta per più
 * persone insieme.
 *
 * - activities.site_max_seats: posti al massimo per richiesta (0 = il limite generale, 10), come nel plugin.
 * - public_requests.seats: posti chiesti, contati dal tetto per email; enrollment_id: l'iscrizione nata da una richiesta di
 *   corso (session_id vuoto). Una richiesta «booked» ha la prenotazione oppure l'iscrizione.
 * - app.public_request_people: le altre persone di una richiesta già prenotata, con la loro prenotazione, per liberare tutti i
 *   posti insieme se il pagamento non arriva. Chi ha scritto resta sulla richiesta; i dati del modulo degli altri stanno cifrati in
 *   applicant_enc solo finché la richiesta non si prenota. Le righe seguono la richiesta.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities ADD COLUMN site_max_seats smallint NOT NULL DEFAULT 0 CHECK (site_max_seats BETWEEN 0 AND 10)');
        DB::statement('ALTER TABLE app.public_requests ADD COLUMN seats smallint NOT NULL DEFAULT 1 CHECK (seats BETWEEN 1 AND 10), ADD COLUMN enrollment_id uuid');
        DB::statement('ALTER TABLE app.public_requests ADD CONSTRAINT public_requests_enrollment_fk FOREIGN KEY (org_id, enrollment_id) REFERENCES app.enrollments(org_id, id)');
        DB::statement('CREATE INDEX public_requests_enrollment ON app.public_requests (org_id, enrollment_id) WHERE enrollment_id IS NOT NULL');
        // Il vincolo «prenotata = con la prenotazione» non aveva un nome: si cerca dal contenuto e si allarga alle iscrizioni.
        DB::statement(<<<'SQL'
            DO $$
            DECLARE found_name text;
            BEGIN
                SELECT conname INTO STRICT found_name FROM pg_constraint
                WHERE conrelid = 'app.public_requests'::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%booking_id IS NOT NULL%';
                EXECUTE format('ALTER TABLE app.public_requests DROP CONSTRAINT %I', found_name);
            END
            $$
        SQL);
        DB::statement("ALTER TABLE app.public_requests ADD CONSTRAINT public_requests_booked_link CHECK (status <> 'booked' OR booking_id IS NOT NULL OR enrollment_id IS NOT NULL)");

        DB::statement(<<<'SQL'
            CREATE TABLE app.public_request_people (
                org_id     uuid     NOT NULL REFERENCES app.orgs(id),
                request_id uuid     NOT NULL,
                seat       smallint NOT NULL CHECK (seat BETWEEN 1 AND 9),
                person_id  uuid     NOT NULL,
                booking_id uuid     NOT NULL,
                PRIMARY KEY (org_id, request_id, seat),
                FOREIGN KEY (org_id, request_id) REFERENCES app.public_requests(org_id, id) ON DELETE CASCADE,
                FOREIGN KEY (org_id, person_id)  REFERENCES app.people(org_id, id),
                FOREIGN KEY (org_id, booking_id) REFERENCES app.session_bookings(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX public_request_people_person ON app.public_request_people (org_id, person_id)');
        DB::statement('CREATE INDEX public_request_people_booking ON app.public_request_people (org_id, booking_id)');
        OrgSchema::isolate('app.public_request_people');
        OrgSchema::grant('app.public_request_people', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.public_request_people');
        DB::statement('ALTER TABLE app.public_requests DROP CONSTRAINT public_requests_booked_link');
        // NOT VALID: le richieste di corso già approvate (senza prenotazione) non fermano il ritorno indietro.
        DB::statement("ALTER TABLE app.public_requests ADD CONSTRAINT public_requests_check CHECK (status <> 'booked' OR booking_id IS NOT NULL) NOT VALID");
        DB::statement('ALTER TABLE app.public_requests DROP COLUMN seats, DROP COLUMN enrollment_id');
        DB::statement('ALTER TABLE app.activities DROP COLUMN site_max_seats');
    }
};
