<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Documenti da copiare nel cloud dell'associazione (decisione del titolare del 9/12/2026, docs/COPIA_CLOUD.md). La copia va
 * solo in uscita: il gestionale resta la fonte e non cancella mai niente nel cloud. Ogni modulo che tiene documenti si
 * registra con il tag TAG e lavora dentro l'associazione (OrgContext).
 */
interface CopyableDocuments
{
    public const TAG = 'saas.cloud-documents';

    /** Nome stabile della fonte, minuscole e trattini bassi: sta nel registro delle copie e non si cambia più. */
    public function key(): string;

    /** La cartella nel cloud, dentro quella dell'anno fiscale (per esempio «Ricevute»). */
    public function folder(): string;

    /**
     * I documenti dell'associazione corrente che hanno ancora il file.
     *
     * @return iterable<CopyableDocument>
     */
    public function documents(): iterable;

    /**
     * Scrive il contenuto in chiaro in $targetPath e restituisce il nome del file, o null se nel frattempo il documento è
     * stato tolto. Il nome si legge solo qui: spesso è cifrato, e decifrarli tutti a ogni giro non serve.
     */
    public function fetchTo(string $id, string $targetPath): ?string;
}
