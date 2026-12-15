<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Quota pagata online con la domanda di adesione (dal plugin): chi ha fatto domanda non ha ancora una scheda, quindi il
 * pagamento nasce senza persona e porta l'identificativo della domanda. Resta «trattenuto» (held) finché la segreteria
 * decide: se la domanda è accolta la quota entra in prima nota sulla scheda nuova, se è respinta il pagamento passa
 * «da controllare» e si restituisce. Nessun dato esistente cambia: i pagamenti di prima hanno sempre la persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.online_payments ALTER COLUMN person_id DROP NOT NULL');
        DB::statement('ALTER TABLE app.online_payments ADD COLUMN application_id uuid');
        DB::statement('ALTER TABLE app.online_payments ADD CONSTRAINT online_payments_payer_check CHECK (person_id IS NOT NULL OR application_id IS NOT NULL)');
        DB::statement('ALTER TABLE app.online_payments DROP CONSTRAINT online_payments_status_check');
        DB::statement("ALTER TABLE app.online_payments ADD CONSTRAINT online_payments_status_check CHECK (status IN ('created', 'pending', 'settled', 'review', 'failed', 'cancelled', 'held'))");
        DB::statement('CREATE INDEX online_payments_application ON app.online_payments (org_id, application_id) WHERE application_id IS NOT NULL');
    }

    public function down(): void {}
};
