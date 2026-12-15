<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/** I testi segnaposto di una sezione: bastano a mostrare lo schema di prova, e li riscrive l'AI (o l'ente) alla fine. */
final class SectionDefaults
{
    /**
     * I tipi che si possono proporre senza materiali: quelli con un'immagine obbligatoria aspettano la tappa dei materiali, e
     * la trasparenza la scrive l'associazione.
     *
     * @return list<SectionType>
     */
    public static function proposable(): array
    {
        return array_values(array_filter(SectionType::cases(), static fn (SectionType $t): bool => ! in_array($t, [SectionType::Transparency, SectionType::TextImage, SectionType::Gallery], true)));
    }

    /** @return array<string, mixed> */
    public static function props(SectionType $type, string $orgName): array
    {
        $props = self::fill($type->fields(), $type === SectionType::Hero ? $orgName : null);
        if ($type === SectionType::Hero) {
            $props += ['cta_label' => 'Unisciti a noi', 'cta_link' => 'pagina:contatti'];
        }
        if ($type === SectionType::Events) {
            $props['limit'] = '3';
        }

        return $props;
    }

    /**
     * @param  array<string, Field>  $fields
     * @return array<string, mixed>
     */
    private static function fill(array $fields, ?string $title): array
    {
        $out = [];
        foreach ($fields as $name => $field) {
            if (! $field->required) {
                continue;
            }
            $out[$name] = match ($field->kind) {
                FieldKind::Text => mb_substr($name === 'title' && $title !== null ? $title : ($name === 'title' ? 'Titolo da scrivere' : 'Da scrivere'), 0, $field->max),
                FieldKind::Long => mb_substr('Qui scriveremo il testo di questa sezione.', 0, $field->max),
                FieldKind::Link => 'pagina:contatti',
                FieldKind::Choice => $field->options[0] ?? '',
                FieldKind::Items => [self::fill($field->items, null), self::fill($field->items, null)],
                default => null,
            };
            if ($out[$name] === null) {
                unset($out[$name]);
            }
        }

        return $out;
    }
}
