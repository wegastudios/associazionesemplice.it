/**
 * Testi personalizzati (Core\Contracts\OrgTexts) nelle pagine dell'area soci: il punto unico in cui si applicano.
 *
 * Alla compilazione i testi scritti nel template che stanno nel catalogo (resources/testi/catalogo.json, posto «web»)
 * diventano una chiamata a $testo('…'): le pagine restano scritte in italiano come prima, senza chiavi. Si toccano solo
 * i testi fissi del template e gli attributi qui sotto, mai i valori ({{ … }}): nomi, note e titoli non cambiano.
 * Fuori dal catalogo, o in un'altra pagina, il template resta com'è.
 */
const TESTO = 2;
const ELEMENTO = 1;
const ATTRIBUTO = 6;
const ESPRESSIONE = 4;
const ATTRIBUTI = new Set(['title', 'placeholder', 'aria-label', 'label', 'alt']);
const PAGINE = /\/(pages\/AreaSoci\/|layouts\/MemberLayout\.vue)/;

/** Una riga sola, come la rende Vue (e come la scrive il catalogo). */
const riga = (s) => s.replace(/[\t\r\n\f ]+/g, ' ');

const espressione = (content, loc, isStatic = false) => ({ type: ESPRESSIONE, content, isStatic, constType: isStatic ? 3 : 0, loc });

/** Trasformazione dei nodi per @vitejs/plugin-vue (template.compilerOptions.nodeTransforms). */
export function trasformaTesti(catalogo) {
    const testi = new Set(catalogo.filter((t) => t.posto === 'web').map((t) => t.testo));

    return (node, context) => {
        if (!PAGINE.test(String(context.filename ?? '').replace(/\\/g, '/'))) {
            return;
        }
        if (node.type === TESTO) {
            const intero = riga(node.content);
            const testo = intero.trim();
            if (testi.has(testo)) {
                // Gli spazi attorno restano: separano il testo dal valore che segue.
                const prima = intero.startsWith(' ') ? '" " + ' : '';
                const dopo = intero.endsWith(' ') ? ' + " "' : '';
                context.replaceNode({ type: 5, content: espressione(`${prima}_ctx.$testo(${JSON.stringify(testo)})${dopo}`, node.loc), loc: node.loc });
            }
        } else if (node.type === ELEMENTO) {
            node.props = node.props.map((p) => (p.type === ATTRIBUTO && ATTRIBUTI.has(p.name) && p.value && testi.has(p.value.content)
                ? { type: 7, name: 'bind', rawName: `:${p.name}`, arg: espressione(p.name, p.loc, true), exp: espressione(`_ctx.$testo(${JSON.stringify(p.value.content)})`, p.loc), modifiers: [], loc: p.loc }
                : p));
        }
    };
}
