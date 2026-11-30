<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * I corsi mensili che esistono già passano al primo mese in proporzione («share»), come deciso dal titolare il 25/11/2026:
 * «la scelta di default è proporzionale, quindi applichiamo quella ai corsi esistenti».
 *
 * Vale solo per le iscrizioni nuove da ora: la proporzione si fissa all'iscrizione (enrollments.trial_from/left/total) e le
 * iscrizioni già fatte non la hanno, quindi i loro importi restano quelli di prima. Il valore di base della colonna resta
 * «full»: i corsi nuovi del gestionale partono comunque «share» dal modulo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE app.activities SET first_month = 'share' WHERE kind = 'course' AND billing = 'monthly' AND first_month = 'full'");
    }

    public function down(): void
    {
        // Nessun ritorno: non si sa più quali corsi erano «full» per scelta.
    }
};
