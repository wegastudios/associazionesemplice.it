<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Cedi il posto» (dal plugin, transfer_booking). Chi riceve il posto ha una prenotazione sua (quindi un biglietto QR nuovo);
 * quella di chi lo cede resta annullata con transferred_to = la persona che l'ha ricevuto.
 *
 * Il legame incasso-prenotazione (app.booking_payments) non si modifica: la tabella nuova dice a quale prenotazione conta
 * oggi un incasso che ha cambiato posto, e vale al posto di quello originale.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.session_bookings ADD COLUMN transferred_to uuid');
        DB::statement('ALTER TABLE app.session_bookings ADD CONSTRAINT session_bookings_transferred_to_fk FOREIGN KEY (org_id, transferred_to) REFERENCES app.people(org_id, id)');
        DB::statement('CREATE INDEX session_bookings_transferred_to ON app.session_bookings (org_id, transferred_to) WHERE transferred_to IS NOT NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE app.booking_payment_moves (
                org_id         uuid        NOT NULL REFERENCES app.orgs(id),
                transaction_id uuid        NOT NULL,
                booking_id     uuid        NOT NULL,
                moved_at       timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, transaction_id),
                FOREIGN KEY (org_id, transaction_id) REFERENCES app.transactions(org_id, id),
                FOREIGN KEY (org_id, booking_id)     REFERENCES app.session_bookings(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX booking_payment_moves_booking ON app.booking_payment_moves (org_id, booking_id)');
        OrgSchema::isolate('app.booking_payment_moves');
        OrgSchema::grant('app.booking_payment_moves', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.booking_payment_moves');
        DB::statement('ALTER TABLE app.session_bookings DROP COLUMN transferred_to');
    }
};
