<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Texts\TermChoice;
use App\Modules\Core\Texts\TextCatalog;
use Illuminate\Database\DatabaseManager;

/**
 * Testi personalizzati dell'associazione corrente (dal plugin, TextsEngine e Terms; interruttore `custom_texts`): tipo di
 * ente e termini, e i singoli testi cambiati. Si applicano in due punti soltanto:
 *
 *  - nel codice, dove un testo si scrive: OrgTexts::say('Corso annullato: {attivita}', ['attivita' => $nome]);
 *  - nelle pagine dell'area soci, che ricevono i testi cambiati con {@see self::browser()} (resources/js/testi).
 *
 * Si cambia il modello, prima di metterci i valori: nomi, note e titoli non passano mai da qui. Un testo fuori dal
 * catalogo ({@see TextCatalog}) resta com'è. A interruttore spento, o fuori da un'associazione, torna il testo di partenza
 * senza leggere nulla. Una lettura per associazione; si svuota a ogni richiesta, lavoro e comando (CoreServiceProvider).
 */
final class OrgTexts
{
    /** @var array<string, array<string, string>> per associazione: testo di partenza => testo in vigore (solo quelli cambiati) */
    private array $loaded = [];

    public function __construct(
        private readonly Features $features,
        private readonly OrgContext $context,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * Il testo in vigore per l'associazione corrente, con i valori al posto dei segnaposto.
     *
     * @param  array<string, string>  $vars
     */
    public static function say(string $text, array $vars = []): string
    {
        return app(self::class)->text($text, $vars);
    }

    /** @param  array<string, string>  $vars */
    public function text(string $text, array $vars = []): string
    {
        $text = $this->changed()[$text] ?? $text;
        $values = [];
        foreach ($vars as $name => $value) {
            $values['{'.$name.'}'] = $value;
        }

        // strtr passa una volta sola: un valore che contiene un segnaposto resta testo.
        return $values === [] ? $text : strtr($text, $values);
    }

    /** Lavorano per l'associazione corrente? */
    public function enabled(): bool
    {
        return $this->context->current() !== null && $this->features->enabled(Feature::CustomTexts);
    }

    /**
     * I testi cambiati delle pagine dell'area soci (testo di partenza => testo in vigore); null se non c'è niente da cambiare.
     *
     * @return array<string, string>|null
     */
    public function browser(): ?array
    {
        $changed = $this->changed();
        $out = [];
        foreach ($changed === [] ? [] : TextCatalog::all() as $e) {
            if ($e['web'] && isset($changed[$e['text']])) {
                $out[$e['text']] = $changed[$e['text']];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * I testi scritti dall'associazione (app.custom_texts), così come sono salvati.
     *
     * @return array<string, string> per chiave del catalogo
     */
    public function custom(): array
    {
        $out = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.custom_texts')->get(['key', 'text']) as $r) {
            if (is_string($r->key ?? null) && is_string($r->text ?? null)) {
                $out[$r->key] = $r->text;
            }
        }

        return $out;
    }

    /** Solo testo, su una riga: via tag, collegamenti del Markdown delle email e caratteri di controllo. */
    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', str_replace(['<', '>', '[', ']', '`'], '', $text)));
    }

    /** Dimentica le letture: dopo un salvataggio e a ogni richiesta, lavoro in coda e comando. */
    public function flush(): void
    {
        $this->loaded = [];
    }

    /** @return array<string, string> */
    private function changed(): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $org = $this->context->require()->id;

        return $this->loaded[$org] ??= $this->build();
    }

    /** @return array<string, string> */
    private function build(): array
    {
        $custom = $this->custom();
        // Le impostazioni vivono quanto la richiesta, questo servizio quanto il processo: si chiedono ogni volta.
        $terms = TermChoice::current(app(OrgSettings::class));
        $out = [];
        foreach (TextCatalog::all() as $key => $e) {
            $own = self::plain($custom[$key] ?? '');
            // Un testo salvato a cui manca un segnaposto (il testo di partenza è cambiato) non vale: perderebbe un dato.
            $now = $own !== '' && TextCatalog::missing($e['text'], $own) === [] ? $own : $terms->apply($e['text']);
            if ($now !== $e['text']) {
                $out[$e['text']] = $now;
            }
        }

        return $out;
    }
}
