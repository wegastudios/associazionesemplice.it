<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Il dispositivo delle notifiche ricorda la sessione con cui è stato attivato: quando il socio esce da quel dispositivo
 * (o la sessione si chiude), le notifiche su quel telefono si spengono. I dispositivi esistenti restano senza sessione e
 * si tolgono solo con «esci da tutti i dispositivi». Nessun dato esistente cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.push_subscriptions ADD COLUMN session_id uuid');
        DB::statement('CREATE INDEX push_subscriptions_session ON app.push_subscriptions (org_id, session_id) WHERE session_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS app.push_subscriptions_session');
        DB::statement('ALTER TABLE app.push_subscriptions DROP COLUMN session_id');
    }
};
