<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prenotazione per altre persone dall'area soci (dal plugin, bookings.booked_by / declined_at / confirmed_at):
 * - booked_by: chi ha prenotato per un'altra persona e ne paga il contributo (null = la persona stessa o la segreteria);
 * - declined_at: l'altro socio si è tolto (per quella data nessun altro socio può più prenotarlo);
 * - confirmed_at: l'altro socio ha confermato (la prenotazione è sua, il contributo resta a chi ha prenotato).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.session_bookings ADD COLUMN booked_by uuid, ADD COLUMN declined_at timestamptz, ADD COLUMN confirmed_at timestamptz');
        DB::statement('ALTER TABLE app.session_bookings ADD CONSTRAINT session_bookings_booked_by_fk FOREIGN KEY (org_id, booked_by) REFERENCES app.people(org_id, id)');
        DB::statement('CREATE INDEX session_bookings_booked_by ON app.session_bookings (org_id, booked_by) WHERE booked_by IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.session_bookings DROP COLUMN booked_by, DROP COLUMN declined_at, DROP COLUMN confirmed_at');
    }
};
