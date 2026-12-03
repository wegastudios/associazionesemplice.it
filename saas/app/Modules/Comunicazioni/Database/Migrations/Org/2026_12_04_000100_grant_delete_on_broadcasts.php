<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * Chi toglie l'add-on Comunicazioni: dopo 12 mesi il lavoro notturno cancella anche le comunicazioni (testi, totali),
 * quindi serve il permesso di cancellare le righe di app.broadcasts. Nient'altro cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrgSchema::grant('app.broadcasts', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        // Il permesso in più non fa danni: niente da togliere.
    }
};
