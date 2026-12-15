<?php

declare(strict_types=1);

/*
 * Nel template Vue conosce solo pochi nomi del browser (Math, Date, JSON…): con gli altri la pagina resta bianca, mentre il
 * server risponde 200. Difetto trovato nella prova generale del 15/12/2026: `new URLSearchParams` in Sport/Tessere.vue.
 * Questi nomi si usano nello script, in una funzione che il template chiama.
 */

/** @return list<string> i nomi del browser usati nelle espressioni del template */
function browserGlobals(string $source): array
{
    if (preg_match('/<template>(.*)<\/template>/s', $source, $template) !== 1) {
        return [];
    }
    preg_match_all('/\s(?:v-[\w:.-]+|[:@#][\w:.\[\]-]+)="([^"]*)"|\{\{(.*?)\}\}/s', $template[1], $m);
    $found = [];
    foreach ([...$m[1], ...$m[2]] as $expression) {
        $code = (string) preg_replace("/'[^']*'/", "''", $expression);
        if (preg_match_all('/(?<![\w.$])(?:new\s+(URLSearchParams|URL|FormData|Blob)\b|(window|document|navigator|location|localStorage|sessionStorage)\s*\.|(confirm|alert|prompt|fetch|setTimeout|structuredClone)\s*\()/', $code, $names) > 0) {
            $found = [...$found, ...array_filter([...$names[1], ...$names[2], ...$names[3]])];
        }
    }

    return array_values(array_unique($found));
}

it('riconosce un nome del browser nel template (la prova non è vuota)', function (): void {
    expect(browserGlobals('<template><a :href="`/x?${new URLSearchParams({ a: 1 })}`">x</a></template>'))->toBe(['URLSearchParams'])
        ->and(browserGlobals('<template><button @click="window.print()">x</button></template>'))->toBe(['window'])
        ->and(browserGlobals("<script setup>const u = () => new URLSearchParams();</script><template><a :href=\"u()\">{{ Math.max(1, 2) }} {{ r.location.name }} {{ 'window.x' }}</a></template>"))->toBe([]);
});

it('nessuna pagina Vue usa nel template nomi del browser che Vue non conosce', function (): void {
    $base = dirname(__DIR__, 2).'/resources/js';
    $violations = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'vue') {
            continue;
        }
        foreach (browserGlobals((string) file_get_contents($file->getPathname())) as $name) {
            $violations[] = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1)).": {$name}";
        }
    }

    expect($violations)->toBe([]);
});
