<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Eventi a turni (piano turni del 4/12/2026, PR 4; come il plugin 1.4.0): ogni data dell'evento con prenotazioni si divide
 * in turni di slot_minutes minuti. slot_mode: «single» = un turno, una prenotazione (una persona o un gruppo prenotato
 * insieme); «seats» = i posti della data valgono per ogni turno. 0 = senza turni, come finora.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.activities
                ADD COLUMN slot_minutes smallint NOT NULL DEFAULT 0 CHECK (slot_minutes = 0 OR slot_minutes BETWEEN 5 AND 720),
                ADD COLUMN slot_mode text CHECK (slot_mode IN ('single', 'seats')),
                ADD CONSTRAINT activities_slot_mode CHECK ((slot_minutes = 0) = (slot_mode IS NULL))
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP CONSTRAINT activities_slot_mode, DROP COLUMN slot_mode, DROP COLUMN slot_minutes');
    }
};
