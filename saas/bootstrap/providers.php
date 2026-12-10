<?php

declare(strict_types=1);

use App\Modules\Ai\Providers\AiServiceProvider;
use App\Modules\AreaSoci\Providers\AreaSociServiceProvider;
use App\Modules\Attivita\Providers\AttivitaServiceProvider;
use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\Backup\Providers\BackupServiceProvider;
use App\Modules\Cifratura\Providers\CifraturaServiceProvider;
use App\Modules\Comunicazioni\Providers\ComunicazioniServiceProvider;
use App\Modules\Contabilita\Providers\ContabilitaServiceProvider;
use App\Modules\CopiaCloud\Providers\CopiaCloudServiceProvider;
use App\Modules\Core\Providers\AuthServiceProvider;
use App\Modules\Core\Providers\CoreServiceProvider;
use App\Modules\Crediti\Providers\CreditiServiceProvider;
use App\Modules\Fatturazione\Providers\FatturazioneServiceProvider;
use App\Modules\Piattaforma\Providers\PiattaformaServiceProvider;
use App\Modules\Portale\Providers\PortaleServiceProvider;
use App\Modules\Risorse\Providers\RisorseServiceProvider;
use App\Modules\Sito\Providers\SitoServiceProvider;
use App\Modules\Soci\Providers\SociServiceProvider;
use App\Modules\Sport\Providers\SportServiceProvider;
use App\Modules\VitaAssociativa\Providers\VitaAssociativaServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    CoreServiceProvider::class,
    AuthServiceProvider::class,
    CifraturaServiceProvider::class,
    AuditServiceProvider::class,
    PiattaformaServiceProvider::class,
    PortaleServiceProvider::class,
    BackupServiceProvider::class,
    ContabilitaServiceProvider::class,
    SociServiceProvider::class,
    AttivitaServiceProvider::class,
    RisorseServiceProvider::class,
    CreditiServiceProvider::class,
    AreaSociServiceProvider::class,
    // Add-on in costruzione (saas/docs/ADDON.md): ognuno lavorato da una sessione diversa, solo dentro il suo modulo.
    ComunicazioniServiceProvider::class,
    VitaAssociativaServiceProvider::class,
    SportServiceProvider::class,
    FatturazioneServiceProvider::class,
    SitoServiceProvider::class,
    AiServiceProvider::class,
    CopiaCloudServiceProvider::class,
];
