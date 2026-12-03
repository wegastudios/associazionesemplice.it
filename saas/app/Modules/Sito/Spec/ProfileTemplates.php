<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/**
 * Specifica di partenza per profilo (saas/docs/SITI.md §3.2): le pagine e le sezioni da cui l'AI parte, e il sito che si
 * ottiene se l'AI non risponde. I testi sono neutri: il cliente li modifica e l'AI li riscrive con i dati dell'ente.
 */
final class ProfileTemplates
{
    /** @return array<string, mixed> specifica valida (SpecValidator) */
    public static function starter(Profile $profile, string $orgName): array
    {
        $name = trim($orgName) !== '' ? mb_substr(trim($orgName), 0, 100) : 'La nostra associazione';

        return [
            'version' => SpecValidator::VERSION,
            'profile' => $profile->value,
            'theme' => ['palette' => match ($profile) {
                Profile::Aps => 'viola',
                Profile::Asd => 'mare',
                Profile::Odv => 'bosco',
            }, 'font' => 'moderno'],
            'site' => ['name' => $name, 'tagline' => match ($profile) {
                Profile::Aps => 'Cultura, incontri e attività da vivere insieme',
                Profile::Asd => 'Sport per tutte le età',
                Profile::Odv => 'Insieme per chi ha bisogno',
            }],
            'action' => ['label' => $profile->defaultAction(), 'link' => 'pagina:contatti'],
            'pages' => match ($profile) {
                Profile::Aps => [
                    self::page('home', 'Home', [
                        self::section('apertura', 'hero', ['title' => $name, 'subtitle' => 'Un luogo aperto a tutti, dove scoprire, creare e partecipare.', 'cta_label' => 'Unisciti a noi', 'cta_link' => 'pagina:contatti']),
                        self::section('eventi', 'events', ['title' => 'Prossimi eventi', 'limit' => '3']),
                        self::section('chi-siamo', 'about', ['title' => 'Chi siamo', 'body' => "Siamo un'associazione di promozione sociale. Organizziamo eventi, corsi e momenti di incontro aperti a tutti.\n\nScrivici per conoscerci."]),
                        self::section('corsi', 'courses', ['title' => 'Corsi e attività']),
                    ]),
                    self::page('eventi', 'Eventi', [self::section('calendario', 'events', ['title' => 'Calendario degli eventi', 'limit' => '12'], 2)]),
                    self::page('corsi', 'Corsi', [self::section('elenco-corsi', 'courses', ['title' => 'I nostri corsi', 'show_prices' => true])]),
                    self::contacts(),
                ],
                Profile::Asd => [
                    self::page('home', 'Home', [
                        self::section('apertura', 'hero', ['title' => $name, 'subtitle' => 'Allenamenti, corsi e tornei per ogni età e livello.', 'cta_label' => 'Iscriviti', 'cta_link' => 'pagina:contatti']),
                        self::section('discipline', 'courses', ['title' => 'Le nostre discipline', 'show_prices' => true]),
                        self::section('eventi', 'events', ['title' => 'Appuntamenti', 'limit' => '3']),
                        self::section('chi-siamo', 'about', ['title' => 'Chi siamo', 'body' => "Siamo un'associazione sportiva dilettantistica. Crediamo nello sport come occasione di crescita e di comunità.\n\nVieni a provare."]),
                    ]),
                    self::page('discipline', 'Discipline e orari', [self::section('elenco', 'courses', ['title' => 'Discipline, orari e quote', 'show_prices' => true])]),
                    self::page('eventi', 'Eventi', [self::section('calendario', 'events', ['title' => 'Eventi e tornei', 'limit' => '12'], 2)]),
                    self::safeguarding(),
                    self::contacts(),
                ],
                Profile::Odv => [
                    self::page('home', 'Home', [
                        self::section('apertura', 'hero', ['title' => $name, 'subtitle' => 'Ogni gesto conta: aiutaci ad aiutare.', 'cta_label' => 'Dona', 'cta_link' => 'pagina:sostienici']),
                        self::section('chi-siamo', 'about', ['title' => 'Chi siamo', 'body' => "Siamo un'organizzazione di volontariato. Ci prendiamo cura di chi ha bisogno grazie al tempo e all'impegno di tante persone.\n\nPuoi darci una mano anche tu."]),
                        self::section('eventi', 'events', ['title' => 'Prossimi appuntamenti', 'limit' => '3']),
                        self::section('sostegno', 'support', ['title' => 'Sostienici', 'body' => 'Ogni contributo, piccolo o grande, ci permette di fare di più.', 'five_per_thousand' => true]),
                    ]),
                    self::page('sostienici', 'Sostienici', [self::section('sostegno', 'support', ['title' => 'Come sostenerci', 'body' => 'Puoi donare, destinarci il 5×1000 o diventare volontario.', 'five_per_thousand' => true])]),
                    self::page('eventi', 'Eventi', [self::section('calendario', 'events', ['title' => 'Eventi', 'limit' => '12'], 2)]),
                    self::contacts(),
                ],
            },
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return array<string, mixed>
     */
    private static function page(string $slug, string $title, array $sections): array
    {
        return ['slug' => $slug, 'title' => $title, 'sections' => $sections];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private static function section(string $id, string $type, array $props, int $variant = 1): array
    {
        return ['id' => $id, 'type' => $type, 'variant' => $variant, 'props' => $props];
    }

    /**
     * Pagina «Tutela dei minori e degli atleti» delle società sportive: un testo di impegno neutro. Il modello organizzativo, il
     * codice di condotta e il nome del responsabile li scrive l'associazione (obblighi e modalità: federazione o ente di promozione).
     *
     * @return array<string, mixed>
     */
    private static function safeguarding(): array
    {
        return self::page('tutela-minori', 'Tutela dei minori', [self::section('tutela', 'about', [
            'title' => 'Tutela dei minori e degli atleti',
            'body' => "Vogliamo che ogni bambino, ragazzo e atleta si alleni in un ambiente sicuro e rispettoso.\n\nSe hai un dubbio o vuoi fare una segnalazione puoi scriverci dalla pagina dei contatti: ti ascoltiamo con riservatezza.\n\nQui trovi anche il nostro codice di condotta e il nome del responsabile: aggiungili modificando questo testo.",
        ])]);
    }

    /** @return array<string, mixed> */
    private static function contacts(): array
    {
        return self::page('contatti', 'Contatti', [self::section('contatti', 'contact', ['title' => 'Contatti', 'body' => 'Scrivici o passa a trovarci: ti rispondiamo appena possibile.'])]);
    }
}
