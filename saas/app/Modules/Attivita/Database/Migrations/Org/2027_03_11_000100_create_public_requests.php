<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Richieste di posto dal sito per chi non è socio (dal plugin, EventRequests; fase 1: eventi con date, una persona).
 *
 * - activities.site_requests: i non soci possono chiedere un posto dalla pagina dell'attività sul sito (spento di partenza);
 *   site_approval: la richiesta confermata va approvata dalla segreteria invece di prenotarsi da sola.
 * - app.public_requests: la richiesta, prima da confermare con il collegamento dell'email (new), poi da approvare (approval)
 *   o già prenotata (booked), oppure chiusa (rejected, expired). I dati del modulo sono cifrati (applicant_enc), come le
 *   domande di adesione; del collegamento si tiene solo l'impronta; email_hash serve solo al tetto dei posti per email.
 *   Le righe si cancellano da sole (24 ore se mai confermate, 30 giorni le altre): tengono dati personali.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities ADD COLUMN site_requests boolean NOT NULL DEFAULT false, ADD COLUMN site_approval boolean NOT NULL DEFAULT false');

        DB::statement(<<<'SQL'
            CREATE TABLE app.public_requests (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                activity_id   uuid        NOT NULL,
                session_id    uuid,
                person_id     uuid,
                booking_id    uuid,
                applicant_enc bytea       NOT NULL,
                email_hash    char(64)    NOT NULL CHECK (email_hash ~ '^[a-f0-9]{64}$'),
                token_hash    char(64)    NOT NULL CHECK (token_hash ~ '^[a-f0-9]{64}$'),
                status        text        NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'approval', 'booked', 'rejected', 'expired')),
                created_at    timestamptz NOT NULL DEFAULT now(),
                confirmed_at  timestamptz,
                decided_at    timestamptz,
                decided_by    uuid,
                deadline      timestamptz,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, token_hash),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id) ON DELETE CASCADE,
                FOREIGN KEY (org_id, session_id)  REFERENCES app.activity_sessions(org_id, id) ON DELETE CASCADE,
                FOREIGN KEY (org_id, person_id)   REFERENCES app.people(org_id, id),
                FOREIGN KEY (org_id, booking_id)  REFERENCES app.session_bookings(org_id, id),
                CHECK (status <> 'booked' OR booking_id IS NOT NULL),
                CHECK (deadline IS NULL OR status = 'booked')
            )
        SQL);
        DB::statement('CREATE INDEX public_requests_activity ON app.public_requests (org_id, activity_id)');
        DB::statement('CREATE INDEX public_requests_session ON app.public_requests (org_id, session_id) WHERE session_id IS NOT NULL');
        DB::statement('CREATE INDEX public_requests_person ON app.public_requests (org_id, person_id) WHERE person_id IS NOT NULL');
        DB::statement('CREATE INDEX public_requests_booking ON app.public_requests (org_id, booking_id) WHERE booking_id IS NOT NULL');
        DB::statement('CREATE INDEX public_requests_status ON app.public_requests (org_id, status, created_at)');
        DB::statement('CREATE INDEX public_requests_email ON app.public_requests (org_id, email_hash, created_at)');
        OrgSchema::isolate('app.public_requests');
        OrgSchema::grant('app.public_requests', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.public_requests');
        DB::statement('ALTER TABLE app.activities DROP COLUMN site_requests, DROP COLUMN site_approval');
    }
};
