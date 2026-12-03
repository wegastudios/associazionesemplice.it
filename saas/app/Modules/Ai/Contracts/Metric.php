<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;

/**
 * Una metrica per le domande sui dati (saas/docs/AI.md): un calcolo predefinito che restituisce SOLO numeri aggregati
 * dell'associazione corrente. Ogni modulo le dichiara in una {@see MetricSource}. L'AI non vede righe né scrive SQL:
 * sceglie una metrica di questo catalogo e i suoi parametri, il gestionale la esegue con i permessi dell'operatore.
 */
interface Metric
{
    /** Identificativo stabile, minuscole e punti (es. «members.active»). */
    public function id(): string;

    /** Nome per chi legge la risposta. */
    public function label(): string;

    /** Cosa misura, per l'AI: una o due frasi, senza dati. */
    public function description(): string;

    /** Il permesso che l'operatore deve avere perché la metrica esista per lui. */
    public function ability(): Ability;

    /** La funzione che deve lavorare per l'associazione (null = sempre). */
    public function feature(): ?Feature;

    /**
     * I parametri che la metrica usa, tra quelli di {@see MetricQuery}: «years», «year», «date», «kind».
     *
     * @return list<string>
     */
    public function params(): array;

    /**
     * Valori ammessi per «kind», se lo usa (valore => descrizione).
     *
     * @return array<string, string>
     */
    public function kinds(): array;

    public function run(MetricQuery $query): MetricTable;
}
