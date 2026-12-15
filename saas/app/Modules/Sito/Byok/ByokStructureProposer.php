<?php

declare(strict_types=1);

namespace App\Modules\Sito\Byok;

use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Sito\Contracts\StructureProposer;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SectionDefaults;
use RuntimeException;

/** Propone gli schemi con il fornitore e la chiave dell'associazione (stesso livello AI del sito, scopo «site»). */
final readonly class ByokStructureProposer implements StructureProposer
{
    public function __construct(private TextGeneration $ai) {}

    public function propose(Profile $profile, string $orgName, array $brief, ?array $feedback): array
    {
        $types = implode(', ', array_map(static fn ($t): string => $t->value, SectionDefaults::proposable()));
        $system = "Sei l'architetto dell'informazione del sito web di un'associazione italiana. Rispondi SOLO con un oggetto JSON, senza altro testo.\n"
            .'Forma: {"proposals":[{"name","summary","pages":[{"slug","title","sections":[{"type","variant"}]}]}]}.'."\n"
            ."Dai esattamente 5 proposte DIVERSE tra loro. Ogni proposta ha esattamente 4 pagine, con questi slug: home, eventi (eventi e risorse), diventa-socio, contatti. Da 2 a 7 sezioni per pagina, nessun testo: solo il tipo e la variante (1 o 2).\n"
            ."Tipi ammessi: {$types}. La home comincia con hero; diventa-socio contiene join; contatti contiene contact; eventi contiene events. name: max 30 caratteri, summary: una frase di max 120 caratteri, in italiano.";
        $user = ["Associazione: {$orgName}", 'Tipo di ente: '.$profile->value];
        foreach ($brief as $question => $answer) {
            $user[] = "{$question}: {$answer}";
        }
        if ($feedback !== null) {
            $user[] = 'Nel giro scorso il cliente ha preferito questa proposta: '.json_encode($feedback['chosen'], JSON_UNESCAPED_UNICODE);
            if ($feedback['note'] !== '') {
                $user[] = 'e chiede di cambiare: '.$feedback['note'];
            }
        }
        $raw = trim($this->ai->complete('site', $system, implode("\n", $user)));
        if (str_starts_with($raw, '```')) {
            $raw = trim((string) preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $raw));
        }
        $data = json_decode($raw, true);
        $list = is_array($data) && is_array($data['proposals'] ?? null) ? $data['proposals'] : null;
        if ($list === null || ! array_is_list($list)) {
            throw new RuntimeException('La risposta del fornitore non conteneva le proposte.');
        }
        /** @var list<array<string, mixed>> $list */

        return $list;
    }
}
