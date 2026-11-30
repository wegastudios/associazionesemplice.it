<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Cancella l'iscrizione» (passo R2, cancellazioni e rimborsi): come nel plugin la riga dell'iscrizione si toglie, dopo
 * aver restituito o annullato gli incassi non fruiti. Serve il permesso di cancellare sulla tabella.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('GRANT DELETE ON app.enrollments TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('REVOKE DELETE ON app.enrollments FROM '.OrgSchema::appRole());
    }
};
