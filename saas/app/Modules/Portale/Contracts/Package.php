<?php

declare(strict_types=1);

namespace App\Modules\Portale\Contracts;

/** Pacchetti vendibili (PERIMETRO.md §4 e §7.1). I codici sono quelli del contratto con il portale. */
enum Package: string
{
    case MemberArea = 'member_area';
    case Resources = 'resources';
    case Site = 'site';
    case CustomDomain = 'custom_domain';
    case DedicatedDatabase = 'dedicated_db';
    case EInvoice = 'einvoice';
    case Communications = 'communications';
    case AdvancedAccounting = 'advanced_accounting';
    case AssociationLife = 'association_life';
    case Sport = 'sport';

    // Add-on delle funzioni che c'erano già (piano add-on del 2/12/2026, proposte approvate dal titolare):
    // Tesoreria = fondi e rimborsi ai volontari (poi preventivo e report di gestione); Fiscale = la parte fiscale
    // (spese ai fondi e quadratura, poi IVA, 5 per mille, L.398).
    case Treasury = 'treasury';
    case Fiscal = 'fiscal';
    // AI con la propria chiave (3/12/2026): voce a parte, senza costo, per tutte le funzioni AI (modulo Ai).
    case AiByok = 'ai_byok';
    // App dei soci (3/12/2026): PWA, notifiche push e tessera nel Wallet dell'area soci, add-on a sé; pacchetti e prezzo si decidono dopo.
    case MemberApp = 'member_app';
    // Archivio documenti (nome dal 9/12/2026, prima «Archivio di legge»): spazio dove i documenti restano fino a 10 anni, non conservazione a norma; oggi richiede il pacchetto einvoice, nessun limite.
    case EInvoiceArchive = 'einvoice_archive';
    // Archivio documenti per tutti i documenti (9/12/2026, piano approvato da Luca): decide solo per quanto restano i file
    // (10 anni invece di 12 mesi dopo la chiusura dell'anno); lo spazio in più si compra a parte. einvoice_archive vale
    // come suo sinonimo (OrgEntitlements::has()).
    case DocumentsArchive = 'documents_archive';
}
