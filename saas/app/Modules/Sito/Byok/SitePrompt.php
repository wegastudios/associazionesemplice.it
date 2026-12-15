<?php

declare(strict_types=1);

namespace App\Modules\Sito\Byok;

use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Spec\Field;
use App\Modules\Sito\Spec\FieldKind;
use App\Modules\Sito\Spec\SectionType;

/**
 * Le istruzioni per l'AI: la forma esatta della specifica (generata dai tipi di sezione, quindi sempre allineata al
 * validatore) e i soli testi del sito. Nessun dato dei soci entra mai qui.
 */
final class SitePrompt
{
    public static function system(): string
    {
        $types = [];
        foreach (SectionType::cases() as $type) {
            $types[] = "- {$type->value} (variant 1-{$type->variants()}): ".self::describe($type->fields());
        }

        return "Sei l'autore dei testi del sito web di un'associazione italiana. Rispondi SOLO con un oggetto JSON, senza altro testo prima o dopo.\n"
            .'Forma: {"version":1,"profile":...,"theme":{"palette":...,"font":...},"site":{"name","tagline"},"pages":[{"slug","title","description","sections":[{"id","type","variant","props":{...}}]}]}.'."\n"
            ."Lunghezze massime: site.name 120 caratteri, site.tagline 160, title di ogni pagina 80, description di ogni pagina 200 (facoltativa). "
            ."Gli id delle sezioni usano solo lettere minuscole, numeri e trattini (al massimo 40 caratteri); gli slug delle pagine solo minuscole, numeri e trattini. variant è un numero intero (1, 2, 3…), mai un testo.\n"
            ."Mantieni profile, theme, gli slug delle pagine e gli id delle sezioni della bozza ricevuta, salvo richiesta esplicita. Non aggiungere chiavi sconosciute e non inventare link (solo https, mailto, tel, pagina:slug, #ancora).\n"
            .'Le immagini: non inventarne di nuove; quelle già presenti nella bozza (oggetti con "asset") copiale identiche, nello stesso campo, senza cambiarle né toglierle.'."\n"
            ."Scrivi in italiano, tono caldo e chiaro, senza promettere nulla che non sia nella bozza o nelle risposte. Rispetta le lunghezze massime. Non compilare mai la sezione transparency (contributi pubblici): la scrive l'associazione.\n"
            ."Sezioni ammesse e relativi campi (max = caratteri; il segno * dopo un campo vuol dire che è obbligatorio e va sempre compilato):\n".implode("\n", $types);
    }

    public static function user(WriterRequest $request): string
    {
        $parts = ["Associazione: {$request->orgName}", 'Tipo di ente: '.$request->profile->value];
        foreach ($request->brief as $question => $answer) {
            $parts[] = "{$question}: {$answer}";
        }
        if ($request->instruction !== null && $request->instruction !== '') {
            $parts[] = 'Indicazione del cliente: '.$request->instruction;
        }
        $parts[] = 'Bozza attuale (le sezioni con "locked": true non vanno cambiate):';
        $parts[] = (string) json_encode($request->current ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return implode("\n", $parts);
    }

    /** @param  array<string, Field>  $fields */
    private static function describe(array $fields): string
    {
        $out = [];
        foreach ($fields as $name => $field) {
            $out[] = $name.':'.match ($field->kind) {
                FieldKind::Text, FieldKind::Long => "testo max {$field->max}",
                FieldKind::Link => 'link',
                FieldKind::Flag => 'true/false',
                FieldKind::Choice => 'uno tra '.implode('|', $field->options),
                FieldKind::Items => "elenco max {$field->max} di {".self::describe($field->items).'}',
                FieldKind::Image => 'immagine (copiala identica dalla bozza se c\'è; altrimenti omettila)',
            }.($field->required ? '*' : '');
        }

        return implode(', ', $out);
    }
}
