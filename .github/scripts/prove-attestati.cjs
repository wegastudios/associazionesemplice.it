/**
 * Attestati di partecipazione in un browser vero (workflow «Prove in sandbox»), con i dati di prepara-attestati.php (dati.json nella cartella):
 *  1) l'istruttore carica la firma dall'area soci: anteprima su fondo bianco e trasparente, «Conferma», firma salvata (schermate del riquadro);
 *  2) la socia vede «Scarica l'attestato» nell'area soci (1440 e 375 px, senza scorrimento orizzontale) e lo scarico risponde con un PDF.
 *  3) la segreteria: riquadro nella scheda del corso, impostazioni (modello, riga in fondo, firma del presidente), firma nella scheda della persona,
 *     pannello degli attestati (tabella, «Scarica», conferma di «Manda a tutti») e l'avviso con l'esito dell'invio;
 *  4) un dipendente: nella scheda del presidente la nota su chi ne cambia la firma.
 *  Ogni pagina a 1440 e 375 px con lo scorrimento orizzontale a 0. Le email le annota il mu-plugin di prova: le controlla il passo del workflow.
 * Il PDF scaricato resta nella cartella (attestato.pdf) per la schermata della prima pagina.
 * Uso: NODE_PATH=<playwright> node prove-attestati.cjs <sito> <cartella>. Esce con 1 se un controllo non riesce.
 */
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const base = process.argv[2].replace(/\/$/, '');
const out = process.argv[3];
const data = JSON.parse(fs.readFileSync(path.join(out, 'dati.json'), 'utf8'));
let bad = 0;
const lines = [];
const ok = (name, cond, extra = '') => { if (!cond) bad++; lines.push(`- ${cond ? 'ok' : 'ERRORE'}: ${name}${extra ? ' (' + extra + ')' : ''}`); };

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'it-IT' });
  const page = await ctx.newPage();
  page.setDefaultTimeout(20000);
  page.on('pageerror', (e) => { bad++; lines.push('- ERRORE: errore nello script della pagina: ' + e.message); });
  page.on('dialog', (d) => d.accept());
  const text = async () => (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  const login = async (user, pass) => {
    await ctx.clearCookies();
    await page.goto(base + '/wp-login.php');
    await page.fill('#user_login', user);
    await page.fill('#user_pass', pass);
    await Promise.all([page.waitForLoadState('load'), page.click('#wp-submit')]);
  };
  /** Misura dello scorrimento orizzontale e schermata, a 1440 e 375 px; con un selettore, la schermata è solo di quell'elemento. */
  const shots = async (name, sel, reload = true) => {
    for (const w of [1440, 375]) {
      await page.setViewportSize({ width: w, height: 900 });
      if (reload) await page.goto(data.area, { waitUntil: 'load' });
      await page.waitForTimeout(400);
      await page.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
      const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      ok(`${name} a ${w}px senza scorrimento orizzontale`, over <= 0, `${over}px`);
      const el = sel ? page.locator(sel).first() : null;
      if (el && (await el.count())) await el.screenshot({ path: path.join(out, `${name}-${w}.png`) });
      else await page.screenshot({ path: path.join(out, `${name}-${w}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
  };
  /** Come shots(), per le pagine del pannello: con url la pagina si riapre a ogni larghezza, senza url si fotografa quella aperta (l'esito di un invio). */
  // scope: selettore del nostro riquadro. Con scope si misura solo lui (bordo destro suo e dei suoi elementi visibili dentro la finestra): la pagina
  // intorno può già scorrere per conto suo (scheda della persona: il campo del certificato medico, uguale su main; impostazioni: il pulsante
  // dell'informativa privacy), e quella misura si annota soltanto.
  const adminShots = async (name, url, sel, scope, whole) => {
    for (const w of [1440, 375]) {
      await page.setViewportSize({ width: w, height: 900 });
      if (url) await page.goto(url, { waitUntil: 'load' });
      await page.waitForTimeout(400);
      const pageOver = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      const over = scope ? await page.evaluate((s) => {
        const box = document.querySelector(s);
        if (!box) return null;
        const cw = document.documentElement.clientWidth;
        const right = Math.max(box.getBoundingClientRect().right, ...[...box.querySelectorAll('*')].filter((e) => e.getClientRects().length).map((e) => e.getBoundingClientRect().right));
        return right > cw + 1 ? Math.ceil(right - cw) : 0; // come la diagnosi qui sotto: un pixel di arrotondamento non conta
      }, scope) : pageOver;
      if (scope) lines.push(`- misura: ${name} a ${w}px, pagina intera ${pageOver}px (fuori dal riquadro ${scope}, non è un controllo)`);
      const wide = over === null ? 'riquadro ' + scope + ' non trovato' : over > 0 ? await page.evaluate((s) => { // chi esce: i primi elementi, per sapere cosa sistemare
        const cw = document.documentElement.clientWidth;
        const out = (e) => e.getBoundingClientRect().right > cw + 1 && getComputedStyle(e).position !== 'fixed' && !e.closest('#wpadminbar');
        return [...document.querySelectorAll((s ? s + ' ' : 'body ') + '*')].filter((e) => out(e) && !(e.parentElement && out(e.parentElement))).slice(0, 6)
          .map((e) => e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + (e.className && typeof e.className === 'string' ? '.' + e.className.trim().split(/\s+/).join('.') : '') + ' ' + Math.round(e.getBoundingClientRect().right) + (e.name ? '[name=' + e.name + ']' : '') + ' «' + (e.innerText || e.value || '').replace(/\s+/g, ' ').trim().slice(0, 40) + '» in ' + ((e.closest('[id]') || {}).id || '?')).join('; ');
      }, scope || '') : '';
      ok(`${name} a ${w}px senza scorrimento orizzontale${scope ? ' (riquadro ' + scope + ')' : ''}`, over !== null && over <= 0, `${over}px${wide ? ': ' + wide : ''}`);
      if (whole) ok(`${name} a ${w}px: pagina intera senza scorrimento orizzontale`, pageOver <= 0, `${pageOver}px`); // impostazioni e scheda della persona: 0 px
      const el = sel ? page.locator(sel).first() : null;
      if (el && (await el.count())) await el.screenshot({ path: path.join(out, `${name}-${w}.png`) });
      else await page.screenshot({ path: path.join(out, `${name}-${w}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
  };
  try {
    // 1) La firma dell'istruttore, dall'area soci
    await login(data.ins.login, data.ins.pass);
    await page.goto(data.area, { waitUntil: 'load' });
    await page.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
    ok('la mia firma: il riquadro c\'è per l\'istruttore che firma', (await page.locator('#asemf-firma').count()) === 1, (await text()).slice(0, 200));
    await shots('firma-vuota', '#asemf-firma');
    const jpg = path.join(out, 'firma-prova.jpg');
    fs.writeFileSync(jpg, Buffer.from(data.signature, 'base64'));
    await page.goto(data.area, { waitUntil: 'load' });
    await page.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
    await page.setInputFiles('#asemf-firma input[name="asem_signature"]', jpg);
    await Promise.all([page.waitForLoadState('load'), page.locator('#asemf-firma button', { hasText: 'Carica e guarda' }).click()]);
    fs.unlinkSync(jpg);
    await page.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
    const imgs = page.locator('#asemf-firma img[src*="action=asem_front_signature_image"]');
    await page.waitForFunction(() => [...document.querySelectorAll('#asemf-firma img')].every((i) => i.complete), null, { timeout: 10000 }).catch(() => {});
    const loaded = await imgs.evaluateAll((l) => l.filter((i) => i.naturalWidth > 0).length);
    ok('la mia firma: anteprima su fondo bianco e su fondo trasparente', loaded === 2, String(loaded) + ' ' + (await page.locator('#asemf-firma').innerText()).slice(0, 200));
    const src = (await imgs.count()) ? await imgs.first().getAttribute('src') : '';
    const ir = src ? await page.request.get(src) : null;
    ok('la mia firma: l\'immagine arriva come PNG, solo a chi è collegato', !!ir && ir.status() === 200 && (ir.headers()['content-type'] || '').startsWith('image/png'), ir ? `${ir.status()} ${ir.headers()['content-type']}` : 'nessuna immagine');
    ok('la mia firma: nessuna firma nell\'indirizzo', !page.url().includes('base64') && !page.url().includes('png'), page.url());
    await shots('firma-anteprima', '#asemf-firma', false);
    await Promise.all([page.waitForLoadState('load'), page.locator('#asemf-firma button', { hasText: 'Conferma' }).click()]);
    ok('la mia firma: «Conferma» la salva', (await text()).includes('Firma salvata'), (await text()).slice(0, 200));
    await shots('firma-salvata', '#asemf-firma');

    // 2) La socia scarica l'attestato
    await login(data.mem.login, data.mem.pass);
    await page.goto(data.area, { waitUntil: 'load' });
    const btn = page.locator('#asemf-attestati a', { hasText: 'Scarica l\'attestato' }).first();
    ok('area soci: c\'è «Scarica l\'attestato»', (await btn.count()) === 1, (await text()).slice(0, 300));
    await shots('area-attestati', null);
    await shots('area-attestati-sezione', '#asemf-attestati');
    const href = await btn.getAttribute('href');
    const res = await page.request.get(href);
    const type = res.headers()['content-type'] || '';
    const body = await res.body();
    ok('scarico: risponde con un PDF', res.status() === 200 && type.startsWith('application/pdf') && body.slice(0, 4).toString() === '%PDF', `${res.status()} ${type}`);
    ok('scarico: due firme nel PDF (presidente e istruttore)', (body.toString('latin1').match(/\/SMask/g) || []).length === 2);
    fs.writeFileSync(path.join(out, 'attestato.pdf'), body);

    // 3) La segreteria (amministratore di wp-env): riquadro nella scheda del corso, impostazioni, firma nella scheda, pannello e «Manda a tutti»
    const admin = (q) => base + '/wp-admin/admin.php?' + q;
    await login('admin', 'password'); // utente di prova di wp-env, nessun dato vero
    const box = 'tr:has(input[name="attestato_present"])';
    await adminShots('scheda-attivita', admin('page=asem-activity&id=' + data.course), box);
    ok('scheda del corso: il riquadro dell\'attestato c\'è, acceso, con il collegamento al pannello', (await page.locator(box + ' input[name="attestato_on"]:checked').count()) === 1 && (await page.locator(box + ' a[href*="page=asem-attestati"]').count()) === 1);
    const sett = 'table:has(textarea[name="attestato_footer"])';
    await adminShots('impostazioni', admin('page=asem-comms'), sett, sett, true);
    const settText = (await page.locator(sett).innerText()).replace(/\s+/g, ' ');
    ok('impostazioni: modello del testo, riga in fondo e firma del presidente', settText.includes('Testo di partenza') && settText.includes('Riga in fondo') && settText.includes('Firma del presidente') && (await page.locator(sett + ' img[alt]').count()) >= 1, settText.slice(0, 200));
    await adminShots('scheda-persona-firma', admin('page=asem-person&id=' + data.ins_id), '#asem-firma', '#asem-firma', true);
    ok('scheda della persona: la firma caricata dall\'istruttore, con caricamento e cancellazione', (await page.locator('#asem-firma img').count()) === 1 && (await page.locator('#asem-firma input[type="file"]').count()) === 1);
    // Misura di confronto (non è un controllo): la scheda di una persona senza il riquadro della firma, a 375 px
    await page.setViewportSize({ width: 375, height: 900 });
    await page.goto(admin('page=asem-person&id=' + data.mem_id), { waitUntil: 'load' });
    await page.waitForTimeout(400);
    lines.push(`- misura: scheda di una persona senza firma a 375px, scorrimento orizzontale ${await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)}px (riquadro della firma: ${(await page.locator('#asem-firma').count()) ? 'sì' : 'no'})`);
    await page.setViewportSize({ width: 1440, height: 900 });
    const panel = admin('page=asem-attestati&activity_id=' + data.course);
    await page.goto(admin('page=asem-attendance&activity=' + data.course), { waitUntil: 'load' });
    ok('registro presenze: c\'è il pulsante degli attestati', (await page.locator('a.asem-attestati-link').count()) === 1);
    await adminShots('pannello', panel, null);
    await adminShots('pannello-tabella', panel, '.asem-attestati-tabella');
    const table = (await page.locator('.asem-attestati-tabella').innerText()).replace(/\s+/g, ' ');
    ok('pannello: partecipanti con presenze, ore, % e soglia', table.includes('Partecipante Marta') && table.includes('5/5') && table.includes('Pocopresente Bruno') && table.includes('servono') && table.includes('7,5') && table.includes('100%'), table.slice(0, 300));
    ok('pannello: «Scarica» e «Manda per email» per chi raggiunge la soglia', (await page.locator('.asem-attestati-tabella a', { hasText: 'Scarica' }).count()) === 2 && (await page.locator('.asem-attestati-tabella button', { hasText: 'Manda per email' }).count()) === 2);
    const pdfHref = await page.locator('.asem-attestati-tabella a', { hasText: 'Scarica' }).first().getAttribute('href');
    const pr = await page.request.get(pdfHref);
    ok('pannello: «Scarica» risponde con un PDF', pr.status() === 200 && (pr.headers()['content-type'] || '').startsWith('application/pdf'), String(pr.status()));
    const all = page.locator('button.asem-attestati-tutti');
    const conf = (await all.count()) ? await all.getAttribute('data-confirm') : '';
    ok('pannello: «Manda a tutti» chiede conferma dicendo quanti', /alle 2 persone/.test(conf || ''), conf || 'nessun pulsante');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), all.click()]);
    await page.waitForSelector('.notice-success', { timeout: 30000 }).catch(() => {});
    const notice = (await page.locator('.notice-success').first().innerText().catch(() => '')).replace(/\s+/g, ' ');
    ok('manda a tutti: l\'esito dice quanti e quanti senza indirizzo', notice.includes('Attestato mandato a 1 persona') && notice.includes('1 senza indirizzo email'), notice || (await text()).slice(0, 300));
    await adminShots('manda-a-tutti-esito', null, null);

    // 4) Un dipendente: nella scheda del presidente la nota su chi ne cambia la firma, senza caricamento
    await login(data.emp.login, data.emp.pass);
    await adminShots('scheda-presidente-dipendente', admin('page=asem-person&id=' + data.pres_id), '#asem-firma', '#asem-firma');
    const note = (await page.locator('#asem-firma').innerText().catch(() => '')).replace(/\s+/g, ' ');
    ok('scheda del presidente vista da un dipendente: la nota, senza caricamento', note.includes('la cambiano solo gli amministratori') && (await page.locator('#asem-firma input[type="file"]').count()) === 0, note.slice(0, 200));
  } catch (e) {
    bad++;
    lines.push('- ERRORE: ' + String(e.message || e).split('\n')[0]);
  }
  await browser.close();
  fs.appendFileSync(path.join(out, 'esito.md'), '### Attestati\n' + lines.join('\n') + '\n');
  console.log(lines.join('\n'));
  process.exit(bad ? 1 : 0);
})();
