<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La domanda cifrata (question_enc) deve entrare nel passaggio di formato della cifratura (FormatUpgrader), che riscrive
 * la colonna e blocca la riga (FOR UPDATE). Permesso UPDATE sulla SOLA colonna cifrata: il resto della cronologia
 * (metrica, parametri, risposta, autore, data) resta non modificabile dall'applicazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('GRANT UPDATE (question_enc) ON app.ai_questions TO '.OrgSchema::appRole());
    }
};
