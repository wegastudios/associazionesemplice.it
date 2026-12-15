<?php

declare(strict_types=1);

/*
 * I colori dei testi (warn-ink, ok-ink, muted…) cambiano con il tema chiaro o scuro; bg-giallo e bg-white no. Insieme, nel
 * tema scuro il testo sparisce: nella prova generale del 15/12/2026 «Simulazione» nelle fatture era giallo su giallo. Su un
 * fondo fisso va un testo di colore fisso (text-indaco, text-black); per gli avvisi c'è bg-warn-soft con text-warn-ink.
 */

/** @return list<string> i gruppi di classi con un fondo fisso e un testo che segue il tema */
function themedTextOnFixedColor(string $source): array
{
    preg_match_all('/["\'`]([^"\'`]*)["\'`]/', $source, $m);

    return array_values(array_filter($m[1], static fn (string $c): bool => preg_match('/(?<![\w:-])bg-(giallo|white)(?![\w\/-])/', $c) === 1
        && preg_match('/(?<![\w:-])text-(warn-ink|ok-ink|info-ink|ink|muted|accent|danger)(?![\w-])/', $c) === 1));
}

it('riconosce un testo che segue il tema su un fondo fisso (la prova non è vuota)', function (): void {
    expect(themedTextOnFixedColor('<p class="bg-giallo text-sm text-warn-ink">x</p>'))->toBe(['bg-giallo text-sm text-warn-ink'])
        ->and(themedTextOnFixedColor('<p class="bg-warn-soft text-warn-ink">x</p><p class="bg-giallo text-indaco">x</p><p class="bg-white/15 text-ink">x</p>'))->toBe([]);
});

it('nessuna pagina Vue mette un testo che segue il tema su un fondo fisso', function (): void {
    $base = dirname(__DIR__, 2).'/resources/js';
    $violations = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'vue') {
            continue;
        }
        foreach (themedTextOnFixedColor((string) file_get_contents($file->getPathname())) as $classes) {
            $violations[] = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1)).": {$classes}";
        }
    }

    expect($violations)->toBe([]);
});
