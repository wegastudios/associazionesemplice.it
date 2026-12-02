<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Xml;

use DOMDocument;

/**
 * Valida un XML FatturaPA con lo schema ufficiale 1.2.2 dell'Agenzia delle Entrate, copiato in `Resources/schema`.
 * Lo schema delle firme (xmldsig) è un sostituto minimo locale: libxml non deve scaricare niente dalla rete.
 */
final class SchemaValidator
{
    /** @return list<string> messaggi dello schema; lista vuota = XML valido */
    public static function validate(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET)) {
                return self::messages();
            }
            $schema = dirname(__DIR__).'/Resources/schema/fatturapa_v1.2.2.xsd';
            if (! $doc->schemaValidate($schema)) {
                return self::messages();
            }

            return [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    private static function messages(): array
    {
        $out = [];
        foreach (libxml_get_errors() as $error) {
            $out[] = trim($error->message).' (riga '.$error->line.')';
        }

        return $out === [] ? ['XML non valido.'] : $out;
    }
}
