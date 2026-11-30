/**
 * Attestati di partecipazione in un browser vero (workflow «Prove in sandbox»), con i dati di prepara-attestati.php (dati.json nella cartella):
 *  1) l'istruttore carica la firma dall'area soci: anteprima su fondo bianco e trasparente, «Conferma», firma salvata (schermate del riquadro);
 *  2) la socia vede «Scarica l'attestato» nell'area soci (1440 e 375 px, senza scorrimento orizzontale) e lo scarico risponde con un PDF.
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
  } catch (e) {
    bad++;
    lines.push('- ERRORE: ' + String(e.message || e).split('\n')[0]);
  }
  await browser.close();
  fs.appendFileSync(path.join(out, 'esito.md'), '### Attestati\n' + lines.join('\n') + '\n');
  console.log(lines.join('\n'));
  process.exit(bad ? 1 : 0);
})();
