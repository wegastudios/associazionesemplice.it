<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\AccessController;
use App\Modules\Core\Texts\TextCatalog;
use App\Modules\Core\Texts\TextEditor;
use App\Modules\Soci\Contracts\MemberType;
use Symfony\Component\Finder\Finder;

/*
 * Il catalogo dei testi modificabili (resources/testi/catalogo.json): ogni testo è scritto com'è nel codice, così
 * cambiarlo nel codice senza cambiarlo nel catalogo fa fallire la prova; i testi legali e fiscali non ci sono.
 */

/** @return array<string, string> percorso => sorgente */
function textSources(string $dir, string $name): array
{
    $out = [];
    foreach (Finder::create()->files()->in($dir)->name($name) as $file) {
        $out[$file->getRelativePathname()] = $file->getContents();
    }

    return $out;
}

/** @return list<string> le stringhe tra apici dei file PHP indicati, senza le barre di protezione */
function phpStrings(string ...$sources): array
{
    $out = [];
    foreach ($sources as $source) {
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $out[] = $token[1][0] === '"' ? stripcslashes(substr($token[1], 1, -1)) : strtr(substr($token[1], 1, -1), ["\\'" => "'", '\\\\' => '\\']);
            }
        }
    }

    return array_values(array_unique($out));
}

it('ha chiavi e testi unici, di una riga, nella misura che si può salvare', function (): void {
    $all = TextCatalog::all();
    expect(count($all))->toBeGreaterThan(100)->and(array_unique(array_column($all, 'text')))->toHaveCount(count($all));
    foreach ($all as $key => $e) {
        expect($key)->toMatch('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/')
            ->and(strlen($key))->toBeLessThanOrEqual(80)
            ->and($e['text'])->toBe(TextEditor::oneLine($e['text']))
            // Con questi caratteri il testo di partenza non si potrebbe nemmeno risalvare.
            ->and(TextEditor::problem($e['text'], $e['text']))->toBeNull()
            // I termini riconoscono l'apostrofo semplice: il catalogo usa quello del codice.
            ->and($e['web'] && TextCatalog::placeholders($e['text']) !== [])->toBeFalse();
    }
});

it('ogni testo delle pagine è scritto uguale nell\'area soci', function (): void {
    $vue = implode("\n", [...textSources(resource_path('js/pages/AreaSoci'), '*.vue'), (string) file_get_contents(resource_path('js/layouts/MemberLayout.vue'))]);
    $vue = (string) preg_replace('/\s+/', ' ', $vue);
    $labels = array_map(static fn (MemberType $t): string => $t->label(), MemberType::cases());
    $missing = [];
    foreach (TextCatalog::all() as $key => $e) {
        $q = preg_quote($e['text'], '/');
        // Un testo intero tra due tag o valori, un attributo fisso, o una stringa passata a $testo.
        if ($e['web'] && ! in_array($e['text'], $labels, true) && preg_match("/(?:>|\}\}) ?{$q} ?(?:<|\{\{)|=\"{$q}\"|'{$q}'/u", $vue) !== 1) {
            $missing[] = $key;
        }
    }
    expect($missing)->toBe([]);
});

it('ogni testo del codice passa da OrgTexts, e ogni testo passato a OrgTexts è nel catalogo', function (): void {
    $using = array_filter(textSources(app_path('Modules'), '*.php'), static fn (string $s): bool => str_contains($s, 'OrgTexts::say('));
    $strings = phpStrings(...array_values($using));
    $catalog = array_column(TextCatalog::all(), 'text');
    $server = array_column(array_filter(TextCatalog::all(), static fn (array $e): bool => ! $e['web']), 'text');
    expect(array_values(array_diff($server, $strings)))->toBe([]);

    $said = [(string) (new ReflectionClassConstant(AccessController::class, 'SENT'))->getValue()];
    foreach ($using as $source) {
        // I letterali del primo argomento, anche nelle due vie di una scelta: say($x ? 'a' : 'b', …).
        preg_match_all("/OrgTexts::say\((?:[^'()]*\? )?('(?:[^'\\\\]|\\\\.)*')(?: : ('(?:[^'\\\\]|\\\\.)*'))?/", $source, $m);
        $said = [...$said, ...phpStrings('<?php ['.implode(',', array_filter([...$m[1], ...$m[2]])).'];')];
    }
    expect(array_values(array_diff($said, $catalog)))->toBe([]);
});

it('non contiene testi legali, fiscali o di documenti ufficiali', function (): void {
    $legal = '/consens|informativa|privacy|trattament|regolament|statut|verbal|deleg|assemble|votazion|ricevut[ae] (?:n|fiscal|di pagament)|detraib|deducib|erogazion|impost[ae]\b|\bIVA\b|\bbollo\b|codice fiscale|\bart\.|\bD\.?P\.?R|\bD\.?Lgs|\blegge\b(?! vede)|condizioni|autorizz|dichiar/iu';
    $found = [];
    foreach (TextCatalog::all() as $key => $e) {
        if (preg_match($legal, str_replace('lo si legge', '', $e['text'])) === 1) {
            $found[] = $key;
        }
    }
    expect($found)->toBe([]);

    // Nessuna frase dei documenti (informativa, ricevuta, verbale, fattura, attestato) si può cambiare.
    $documents = [];
    foreach (['Soci/Services/PrivacyNotice', 'Contabilita/Receipts/ReceiptPdf', 'VitaAssociativa/Services/MinutePdf', 'Fatturazione/Services/InvoicePdf', 'Attivita/Services/AttestatoPdf'] as $file) {
        $source = (string) file_get_contents(app_path("Modules/{$file}.php"));
        expect($source)->not->toContain('OrgTexts');
        $documents = [...$documents, ...phpStrings($source)];
    }
    expect(array_values(array_intersect(array_column(TextCatalog::all(), 'text'), $documents)))->toBe([]);
});
