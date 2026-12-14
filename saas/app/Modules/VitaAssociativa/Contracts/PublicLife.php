<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Contracts;

/**
 * Ciò che l'associazione ha scelto di rendere pubblico, per il sito: documenti con visibilità «Pubblico (sul sito)» e
 * convenzioni con la spunta di pubblicazione, valide oggi. Si chiama dentro il contesto dell'associazione; con l'add-on
 * Vita associativa spento non c'è niente. Mai il codice sconto delle convenzioni (è per i soci).
 *
 * @phpstan-type PublicDocument array{id: string, title: string, category: string, date: string|null, description: string, extension: string, size: int}
 * @phpstan-type PublicConvention array{name: string, category: string, benefit: string, terms: string, address: string, phone: string, email: string, website: string, valid_to: string|null}
 */
interface PublicLife
{
    /** @return list<PublicDocument> */
    public function documents(): array;

    /** @return array{bytes: string, name: string, mime: string}|null null se il documento non c'è o non è più pubblico */
    public function documentFile(string $id): ?array;

    /** @return list<PublicConvention> */
    public function conventions(): array;
}
