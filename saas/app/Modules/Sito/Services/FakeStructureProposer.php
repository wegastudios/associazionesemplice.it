<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Contracts\StructureProposer;
use App\Modules\Sito\Spec\Profile;

/** Proposte di prova, senza chiamate esterne: cinque varianti fisse per profilo. È anche il riempitivo se l'AI ne dà meno di cinque. */
final readonly class FakeStructureProposer implements StructureProposer
{
    public function propose(Profile $profile, string $orgName, array $brief, ?array $feedback): array
    {
        $join = match ($profile) {
            Profile::Asd => ['join', 'courses'],
            default => ['join'],
        };
        $variants = [
            ['Essenziale', 'Poche sezioni, tutto a colpo d\'occhio.', ['hero', 'about', 'events'], ['events'], $join, ['contact']],
            ['Completa', 'Racconta chi siete, cosa fate e come partecipare.', ['hero', 'about', 'numbers', 'events', 'cta'], ['events', 'places', 'hours'], [...$join, 'faq'], ['contact', 'hours']],
            ['Per le attività', 'Mette in primo piano corsi ed eventi.', ['hero', 'courses', 'events', 'about'], ['events', 'courses'], $join, ['contact']],
            ['Per la comunità', 'Dà spazio alla vostra comunità e a come sostenerla.', ['hero', 'about', 'community', 'support'], ['events', 'places'], [...$join, 'quote'], ['contact', 'community']],
            ['Chiara e guidata', 'Domande frequenti e inviti all\'azione per chi arriva la prima volta.', ['hero', 'about', 'faq', 'cta'], ['events', 'hours'], [...$join, 'faq'], ['contact', 'faq']],
        ];
        $out = [];
        foreach ($variants as [$name, $summary, $home, $events, $member, $contact]) {
            $out[] = ['name' => $name, 'summary' => $summary, 'pages' => [
                ['slug' => 'home', 'title' => 'Home', 'sections' => self::sections($home)],
                ['slug' => 'eventi', 'title' => 'Eventi e risorse', 'sections' => self::sections($events)],
                ['slug' => 'diventa-socio', 'title' => 'Diventa socio', 'sections' => self::sections($member)],
                ['slug' => 'contatti', 'title' => 'Contatti', 'sections' => self::sections($contact)],
            ]];
        }

        return $out;
    }

    /**
     * @param  list<string>  $types
     * @return list<array{type: string, variant: int}>
     */
    private static function sections(array $types): array
    {
        return array_map(static fn (string $t): array => ['type' => $t, 'variant' => 1], $types);
    }
}
