<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Interruttori delle funzioni per singola associazione: l'unico punto che li legge. Regola, nell'ordine:
 *  1. l'impostazione dell'associazione, se c'è (accesa, spenta, accesa anche fuori piano);
 *  2. altrimenti il valore globale della configurazione (la variabile d'ambiente);
 *  3. le dipendenze valgono sempre ({@see Feature::requires()}).
 * Le impostazioni si leggono una volta per richiesta (o lavoro in coda) e per associazione; un cambio vale dalla
 * richiesta successiva. Le scrive solo l'amministrazione della piattaforma.
 */
interface Features
{
    /** Accesa per l'associazione $orgId; senza, per quella corrente; fuori da ogni associazione, il valore globale. */
    public function enabled(Feature $feature, ?string $orgId = null): bool;

    /** Accesa «anche fuori piano»: chi controlla il piano (per esempio AssoCrediti) non lo controlla per questa associazione. */
    public function ignoresPlan(Feature $feature, ?string $orgId = null): bool;

    /** Il valore globale (la configurazione), quello che vale per chi non ha un'impostazione. */
    public function globalDefault(Feature $feature): bool;

    /**
     * Le impostazioni dell'associazione (solo le funzioni che non seguono il globale).
     *
     * @return array<string, FeatureSetting> per valore di Feature
     */
    public function settings(string $orgId): array;

    /**
     * Tutte le impostazioni di tutte le associazioni, per l'esportazione dello staff.
     *
     * @return array<string, array<string, FeatureSetting>> per associazione, poi per valore di Feature
     */
    public function allSettings(): array;

    /** Salva l'impostazione (null = segue il globale: la riga si cancella). La chiama solo l'amministrazione della piattaforma. */
    public function set(string $orgId, Feature $feature, ?FeatureSetting $setting, ?string $staffId): void;

    /**
     * Quanti dati ha l'associazione per ogni funzione (per l'avviso «restano, ma la funzione non lavora»), dai moduli
     * che registrano {@see FeatureData}. Le funzioni senza dati propri non ci sono.
     *
     * @return array<string, int> per valore di Feature
     */
    public function dataCounts(string $orgId): array;
}
