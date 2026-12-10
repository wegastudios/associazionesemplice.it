<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add-on Sport: la dichiarazione dei compensi percepiti altrove è un'autodichiarazione firmata dal collaboratore; si conserva
 * la data della firma insieme alla data di registrazione e all'importo (le dichiarazioni precedenti restano nel registro delle
 * azioni). Le dichiarazioni già inserite restano senza data di firma.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.sport_other_income ADD COLUMN signed_on date');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.sport_other_income DROP COLUMN signed_on');
    }
};
