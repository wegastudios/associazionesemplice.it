<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Eccezioni alle lezioni dei corsi (dal plugin, lesson_exceptions): le lezioni si calcolano dal calendario settimanale e qui
 * si registra solo ciò che cambia, una riga per lezione (corso e data di origine): annullata (cancel), spostata (move, con
 * la nuova data e gli orari facoltativi) o tenuta in un giorno festivo o di chiusura (keep, passo C3).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.lesson_exceptions (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                lesson_date  date        NOT NULL,
                action       text        NOT NULL CHECK (action IN ('cancel', 'move', 'keep')),
                new_date     date,
                new_start    time,
                new_end      time,
                note         text        CHECK (length(note) <= 190),
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, activity_id, lesson_date),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                CHECK ((action = 'move') = (new_date IS NOT NULL)),
                CHECK (new_date IS NULL OR new_date <> lesson_date)
            )
        SQL);
        OrgSchema::isolate('app.lesson_exceptions');
        OrgSchema::grant('app.lesson_exceptions', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.lesson_exceptions');
    }
};
