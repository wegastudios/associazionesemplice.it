<?php

declare(strict_types=1);

/*
 * Nel template di una pagina Vue una costante dello script con lo stesso nome di una prop la nasconde. Difetto trovato
 * nelle prove del 1/12/2026: in Crediti/Pagina.vue il modulo `packs` copriva la prop `packs` (l'elenco dei pacchetti) e
 * la vendita in segreteria non compariva mai. Le costanti si chiamano diversamente dalle prop (per esempio packsForm).
 */

/** @return list<string> le costanti di primo livello che hanno il nome di una prop */
function shadowedProps(string $source): array
{
    $flat = (string) preg_replace('/\s+/', ' ', $source);
    if (preg_match('/defineProps\(\{(.*?)\}\s*\)\s*;/', $flat, $m) !== 1) {
        return [];
    }
    preg_match_all('/^const (\w+) = /m', $source, $consts);
    $found = [];
    foreach ($consts[1] as $name) {
        if (preg_match('/(?:^|[{,])\s*'.preg_quote($name, '/').'\s*:/', $m[1]) === 1) {
            $found[] = $name;
        }
    }

    return $found;
}

it('riconosce una costante che nasconde una prop (la prova non è vuota)', function (): void {
    $page = "const props = defineProps({ packs: { type: Array, default: () => [] }, canSell: Boolean });\nconst packs = useForm({ packs: '' });\nconst sale = useForm({});\n";
    expect(shadowedProps($page))->toBe(['packs'])
        ->and(shadowedProps(str_replace('const packs =', 'const packsForm =', $page)))->toBe([]);
});

it('nessuna pagina Vue ha costanti con il nome di una prop', function (): void {
    $base = dirname(__DIR__, 2).'/resources/js';
    $violations = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'vue') {
            continue;
        }
        foreach (shadowedProps((string) file_get_contents($file->getPathname())) as $name) {
            $violations[] = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1)).": {$name}";
        }
    }

    expect($violations)->toBe([]);
});
