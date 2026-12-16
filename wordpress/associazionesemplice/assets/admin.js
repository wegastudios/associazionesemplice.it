/* Associazione Semplice — interazioni della schermata di amministrazione (nessuna dipendenza). */
(function () {
	'use strict';

	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	var MONTHS = ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];

	function el(tag, attrs, children) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { e.textContent = attrs[k]; } else { e.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { e.appendChild(c); });
		return e;
	}
	function eur(cents) { return new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(cents / 100); }
	function plain(cents) { return (cents / 100).toFixed(2).replace('.', ','); }
	function parseMoney(s) {
		if (s == null) { return null; }
		s = String(s).replace(/[€\s ]/g, '');
		if (!s) { return null; }
		if (s.indexOf(',') > -1) { s = s.replace(/\./g, '').replace(',', '.'); } else if (/^\d{1,3}(\.\d{3})+$/.test(s)) { s = s.replace(/\./g, ''); }
		if (!/^-?\d+(\.\d+)?$/.test(s)) { return null; }
		return Math.round(parseFloat(s) * 100);
	}
	function monthLabel(ym) { return MONTHS[parseInt(ym.substr(5, 2), 10) - 1] + ' ' + ym.substr(0, 4); }
	function shiftMonth(ym, d) {
		var y = parseInt(ym.substr(0, 4), 10), m = parseInt(ym.substr(5, 2), 10) - 1 + d;
		y += Math.floor(m / 12); m = ((m % 12) + 12) % 12;
		return y + '-' + ('0' + (m + 1)).slice(-2);
	}

	/* Popup di licenza: chiudibile solo se il pulsante c'è (prima settimana) */
	document.addEventListener('click', function (e) {
		if (e.target && e.target.id === 'asem-overlay-close') { var o = $('#asem-license-overlay'); if (o) { o.parentNode.removeChild(o); } }
	});

	/* Avvisi chiudibili (Bacheca): la X li chiude e il server li ricorda per qualche giorno */
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('.asem-dismissible .notice-dismiss') : null;
		if (!btn) { return; }
		var box = btn.closest('.asem-dismissible');
		if (!box || !window.ajaxurl) { return; }
		var body = new URLSearchParams();
		body.set('action', 'asem_dismiss_notice');
		body.set('key', box.getAttribute('data-asem-key') || '');
		body.set('days', box.getAttribute('data-asem-days') || '30');
		body.set('nonce', box.getAttribute('data-asem-nonce') || '');
		fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body });
	});

	/* Conferma prima di azioni distruttive */
	document.addEventListener('click', function (e) {
		var t = e.target.closest ? e.target.closest('[data-confirm]') : null;
		if (t && !window.confirm(t.getAttribute('data-confirm'))) { e.preventDefault(); }
	});

	/* «Seleziona tutte»: spunta o toglie tutte le caselle di un gruppo */
	document.addEventListener('change', function (e) {
		var t = e.target;
		var cls = t && t.getAttribute ? t.getAttribute('data-asem-check-all') : null;
		if (!cls) { return; }
		var boxes = document.getElementsByClassName(cls);
		for (var i = 0; i < boxes.length; i++) { if (!(boxes[i].closest && boxes[i].closest('[hidden]'))) { boxes[i].checked = t.checked; } } // le righe nascoste da «Mostra altri» non si toccano
	});

	/* Campi da copiare (link, shortcode): un clic seleziona tutto il testo */
	document.addEventListener('click', function (e) {
		var t = e.target.closest ? e.target.closest('[data-asem-select]') : null;
		if (t && t.select) { t.select(); }
	});

	/* Pulsante «Copia»: mette il testo negli appunti */
	document.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('[data-asem-copy]') : null;
		if (!b) { return; }
		var prev = b.previousElementSibling;
		if (prev && prev.select) { prev.select(); }
		if (navigator.clipboard) {
			navigator.clipboard.writeText(b.getAttribute('data-asem-copy') || '');
			b.textContent = 'Copiato';
		}
	});

	/* Filtri che si applicano appena si cambia la scelta */
	document.addEventListener('change', function (e) {
		var t = e.target.closest ? e.target.closest('[data-asem-autosubmit]') : null;
		if (t && t.form) { t.form.submit(); }
	});

	/* Elenchi lunghi: campo di testo che filtra la select collegata */
	$$('.asem-filter').forEach(function (inp) {
		var sel = $(inp.getAttribute('data-target'));
		if (!sel) { return; }
		var all = $$('option', sel).map(function (o) { return { value: o.value, label: o.textContent }; });
		inp.addEventListener('input', function () {
			var q = inp.value.trim().toLowerCase(), cur = sel.value;
			sel.innerHTML = '';
			all.forEach(function (o) {
				if (!q || o.value === '' || o.label.toLowerCase().indexOf(q) > -1 || o.value === cur) {
					var opt = el('option', { value: o.value, text: o.label });
					if (o.value === cur) { opt.selected = true; }
					sel.appendChild(opt);
				}
			});
		});
	});

	/* Ricerca minima delle persone (per chi non ha l'anagrafica): almeno 3 lettere, al più 10 risultati, solo nome, tessera e stato della quota */
	$$('.asem-minsearch').forEach(function (inp) {
		var sel = $(inp.getAttribute('data-target'));
		if (!sel || !window.ajaxurl) { return; }
		var timer = null, seq = 0, onlyMembers = inp.getAttribute('data-members-only') === '1';
		inp.addEventListener('keydown', function (e) { /* con la tastiera: scrivi, premi Invio e la scelta passa all'elenco dei risultati (senza inviare il modulo) */
			if (e.key === 'Enter') { e.preventDefault(); sel.focus(); }
		});
		inp.addEventListener('input', function () {
			window.clearTimeout(timer);
			var q = inp.value.trim();
			timer = window.setTimeout(function () {
				if (q.length < 3) { return; }
				var mine = ++seq, body = new FormData();
				body.append('action', 'asem_person_search'); body.append('nonce', inp.getAttribute('data-nonce') || ''); body.append('q', q);
				fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).then(function (j) {
					if (mine !== seq || !j || !j.success) { return; }
					var cur = sel.value, curOpt = sel.options[sel.selectedIndex], first = sel.options[0];
					sel.innerHTML = '';
					if (first && first.value === '') { sel.appendChild(first); }
					var shown = 0;
					(j.data.results || []).forEach(function (p) {
						if (onlyMembers && p.type === 'guest') { return; }
						shown++;
						var o = el('option', { value: String(p.id), text: p.label + (p.quota ? ' — ' + p.quota : '') });
						o.setAttribute('data-type', p.type || '');
						if (String(p.id) === cur) { o.selected = true; }
						sel.appendChild(o);
					});
					if (cur && !sel.querySelector('option[value="' + cur + '"]') && curOpt) { curOpt.selected = true; sel.appendChild(curOpt); }
					if (!sel.value && shown === 1 && sel.options.length > 1) { sel.selectedIndex = 1; sel.dispatchEvent(new Event('change', { bubbles: true })); } /* un solo risultato: è già scelto */
				});
			}, 250);
		});
	});

	/* Scheda persona: regole per tipo */
	var typeSel = $('#asem-type');
	if (typeSel) {
		var hints = {
			founder: 'Socio fondatore: tessera sempre rinnovata (scadenza a lungo termine, vedi Impostazioni). Email facoltativa: con l\'email ha subito l\'accesso all\'area soci.',
			ordinary: 'Socio ordinario: la tessera vale per l\'anno fiscale e si rinnova con la quota associativa. Email facoltativa: con l\'email ha subito l\'accesso all\'area soci.',
			volunteer: 'Socio e volontario: come l\'ordinario, e può tenere le attività. Email facoltativa: con l\'email ha subito l\'accesso all\'area soci.',
			athlete: 'Tesserato sportivo: partecipa alle attività ma non è socio. Non entra nel libro soci, non vota e non ha cariche. La tessera vale una stagione sportiva e si rinnova con la quota di tesseramento.',
			guest: 'Ospite: non è socio, partecipa alle attività tramite il socio che lo ospita. Non ha tessera.'
		};
		var applyType = function () {
			var t = typeSel.value, guest = t === 'guest';
			$$('.asem-row-host').forEach(function (r) { r.style.display = guest ? '' : 'none'; });
			$$('.asem-row-card').forEach(function (r) { r.style.display = guest ? 'none' : ''; });
			$$('.asem-email-note').forEach(function (r) { r.style.display = guest ? 'none' : ''; });
			$$('.asem-row-level').forEach(function (r) { r.style.display = guest || t === 'athlete' ? 'none' : ''; });
			$$('.asem-row-exmember').forEach(function (r) { r.style.display = t === 'athlete' ? '' : 'none'; });
			var lvl = $('#asem-level');
			if (lvl) {
				$$('option', lvl).forEach(function (o) {
					var b = o.getAttribute('data-base');
					o.hidden = !!b && b !== t; o.disabled = !!b && b !== t;
				});
				var cur = lvl.options[lvl.selectedIndex];
				if (cur && cur.getAttribute('data-base') && cur.getAttribute('data-base') !== t) { lvl.value = ''; }
			}
			var hint = $('#asem-type-hint'); if (hint) { hint.textContent = hints[t] || ''; }
			var mail = $('#asem-email'); if (mail) { mail.required = false; }
		};
		typeSel.addEventListener('change', applyType);
		applyType();
	}
	/* Impostazioni: mostra solo i campi del gateway scelto */
	var payProvider = $('#asem-pay-provider');
	if (payProvider) {
		var applyProvider = function () {
			var p = payProvider.value;
			var has = function (g) { return p.split('_').indexOf(g) >= 0; };
			$$('.asem-pay-stripe').forEach(function (r) { r.style.display = has('stripe') ? '' : 'none'; });
			$$('.asem-pay-paypal').forEach(function (r) { r.style.display = has('paypal') ? '' : 'none'; });
			$$('.asem-pay-sumup').forEach(function (r) { r.style.display = has('sumup') ? '' : 'none'; });
			$$('.asem-pay-woocommerce').forEach(function (r) { r.style.display = p === 'woocommerce' ? '' : 'none'; });
		};
		payProvider.addEventListener('change', applyProvider);
		applyProvider();
	}

	var nextCard = $('#asem-next-card');
	if (nextCard) {
		nextCard.addEventListener('click', function () { $('#asem-card').value = nextCard.getAttribute('data-next'); });
	}

	/* Nuova attività: campi diversi per tipo */
	var kindSel = $('#asem-kind');
	if (kindSel) {
		var kindHints = {
			course: 'Corso: i soci si iscrivono per mesi e pagano una mensilità (anche gratuita).',
			event: 'Evento una tantum: una data, prenotazione obbligatoria, un contributo per partecipante (anche gratuito).',
			recurring: 'Evento ricorrente: molte date (le aggiungi dopo averlo creato); ci si prenota e si paga data per data.'
		};
		var applyKind = function () {
			var k = kindSel.value;
			$$('.asem-row-event').forEach(function (r) { r.style.display = k === 'event' ? '' : 'none'; });
			$$('.asem-row-sessions').forEach(function (r) { r.style.display = k === 'course' ? 'none' : ''; });
			$$('.asem-row-course').forEach(function (r) { r.style.display = k === 'course' ? '' : 'none'; });
			$$('.asem-row-slots').forEach(function (r) { r.style.display = k === 'event' ? 'none' : ''; }); // turni: eventi ricorrenti e corsi
			$$('.asem-slot-course').forEach(function (r) { r.style.display = k === 'course' ? '' : 'none'; });
			$$('.asem-slot-event').forEach(function (r) { r.style.display = k === 'course' ? 'none' : ''; });
			$$('.asem-row-event input[name="session_date"]').forEach(function (i) { i.required = k === 'event'; });
			$$('.asem-fee-label').forEach(function (l) { l.textContent = k === 'course' ? 'Contributo soci' : 'Contributo soci (a evento)'; });
			var hint = $('#asem-kind-hint'); if (hint) { hint.textContent = kindHints[k] || ''; }
			$$('.asem-resource-block').forEach(function (b) { b.style.display = k === 'recurring' ? 'none' : ''; });
		};
		kindSel.addEventListener('change', applyKind);
		applyKind();
	}

	/* «Condividi il blocco con»: solo i blocchi della risorsa scelta */
	var resSel = $('select[name="resource_id"]'), shareSel = $('select[name="resource_block_share"]');
	if (resSel && shareSel) {
		var filterBlocks = function () {
			Array.prototype.forEach.call(shareSel.options, function (o) {
				var r = o.getAttribute('data-resource');
				var show = !r || r === resSel.value;
				o.hidden = !show; o.disabled = !show;
				if (!show && o.selected) { shareSel.value = ''; }
			});
		};
		resSel.addEventListener('change', filterBlocks);
		filterBlocks();
	}

	/* Programma: righe dinamiche "data + orario" con la spunta "ricorrente" (si ripete ogni settimana fino a una data di fine) */
	$$('.asem-when').forEach(function (wrap) {
		var rows = $('.asem-when-rows', wrap), seq = 0;
		var DEF = JSON.parse(wrap.getAttribute('data-default') || '{}');
		var INIT = JSON.parse(wrap.getAttribute('data-rows') || '[]');
		var DAYNAMES = ['domenica', 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato'];
		function field(label, input) { var l = el('label', { style: 'margin-right:10px' }); l.appendChild(document.createTextNode(label + ' ')); l.appendChild(input); return l; }
		function dayName(v) { if (!v) { return 'settimana'; } var d = new Date(v + 'T12:00:00'); return isNaN(d) ? 'settimana' : DAYNAMES[d.getDay()]; }
		function add(r) {
			r = r || {};
			var i = seq++, n = 'when[' + i + ']';
			var row = el('div', { 'class': 'asem-when-row', style: 'border:1px solid #ccd0d4;border-radius:6px;padding:8px;margin:6px 0;background:#fff' });
			var date = el('input', { type: 'date', name: n + '[date]', value: r.date || DEF.date || '' });
			var from = el('input', { type: 'time', name: n + '[from]', value: r.from || DEF.from || '' });
			var to = el('input', { type: 'time', name: n + '[to]', value: r.to || DEF.to || '' });
			// Scrivendo l'inizio, la fine passa a un'ora dopo se è vuota o non è dopo l'inizio
			function plusHour(t) { var m = /^(\d{2}):(\d{2})$/.exec(t); if (!m) { return ''; } var mins = parseInt(m[1], 10) * 60 + parseInt(m[2], 10) + 60; if (mins > 23 * 60 + 59) { mins = 23 * 60 + 59; } return ('0' + Math.floor(mins / 60)).slice(-2) + ':' + ('0' + (mins % 60)).slice(-2); }
			var last = el('input', { type: 'date', name: n + '[last_day]', value: r.last_day || '' });
			function multiDay() { return !!(last.value && date.value && last.value > date.value); }
			function syncEnd() { if (!multiDay() && from.value && (!to.value || to.value <= from.value)) { to.value = plusHour(from.value); } } // su più giorni l'ora di fine può essere «prima» di quella di inizio
			from.addEventListener('change', syncEnd); from.addEventListener('input', syncEnd);
			var rec = el('input', { type: 'checkbox', name: n + '[recurring]', value: '1' });
			if (r.recurring) { rec.checked = true; }
			row.appendChild(field('Giorno', date));
			row.appendChild(field('dalle', from));
			var lastBox = el('span', { 'class': 'asem-last' });
			lastBox.appendChild(field('fino al', last));
			var conf = el('input', { type: 'checkbox', name: n + '[confirm]', value: '1' });
			var confLabel = el('label', { style: 'margin-right:10px;display:none' }); confLabel.appendChild(conf); confLabel.appendChild(document.createTextNode(' Confermo la durata (oltre 7 giorni)'));
			row.appendChild(lastBox);
			row.appendChild(field('alle', to));
			row.appendChild(confLabel);
			var rl = el('label', { style: 'margin-right:10px' }); rl.appendChild(rec); rl.appendChild(document.createTextNode(' ricorrente')); row.appendChild(rl);
			var rbox = el('span', { 'class': 'asem-rec' });
			var rep = el('select', { name: n + '[repeat]' });
			var dn = el('option', { value: 'weekly', text: 'ogni ' + dayName(date.value) });
			rep.appendChild(dn);
			rep.appendChild(el('option', { value: 'daily', text: 'tutti i giorni' }));
			rep.appendChild(el('option', { value: 'weekdays', text: 'dal lunedì al venerdì' }));
			if (r.repeat) { rep.value = r.repeat; }
			rbox.appendChild(rep);
			rbox.appendChild(document.createTextNode(' '));
			rbox.appendChild(field('fino al', el('input', { type: 'date', name: n + '[end]', value: r.end || '' })));
			row.appendChild(rbox);
			var rm = el('button', { type: 'button', 'class': 'button-link-delete', text: 'Togli' });
			rm.addEventListener('click', function () { row.parentNode.removeChild(row); });
			row.appendChild(rm);
			function days() { var a = new Date(date.value + 'T12:00:00'), b = new Date(last.value + 'T12:00:00'); return isNaN(a) || isNaN(b) ? 0 : Math.round((b - a) / 86400000) + 1; }
			function sync() {
				rbox.style.display = rec.checked ? '' : 'none';
				lastBox.style.display = rec.checked ? 'none' : ''; // le date ricorrenti hanno già «fino al» per la ripetizione
				if (rec.checked) { last.value = ''; }
				confLabel.style.display = !rec.checked && days() > 7 ? '' : 'none';
				if (confLabel.style.display === 'none') { conf.checked = false; }
				dn.textContent = 'ogni ' + dayName(date.value);
			}
			rec.addEventListener('change', sync); date.addEventListener('change', sync); date.addEventListener('input', sync);
			last.addEventListener('change', sync); last.addEventListener('input', sync);
			sync();
			rows.appendChild(row);
		}
		$$('[data-add]', wrap).forEach(function (b) { b.addEventListener('click', function () { add({}); }); });
		if (INIT.length) { INIT.forEach(add); } else { add({}); }
	});

	/* Scheda socio: se il socio è un ente, «Cognome» diventa «Nome dell'ente», «Nome» sparisce e compare la domanda sulla sezione del RUNTS */
	(function () {
		var kind = $('select[name="subject_kind"]');
		if (!kind) { return; }
		var first = $('.asem-row-firstname'), last = $('.asem-row-lastname'), ent = $('.asem-row-entity');
		var lastTh = last ? $('th', last) : null;
		function sync() {
			var isEnt = kind.value === 'entity';
			if (first) { first.style.display = isEnt ? 'none' : ''; if (isEnt) { var f = $('input', first); if (f) { f.value = ''; } } }
			if (lastTh) { lastTh.textContent = isEnt ? 'Nome dell\'ente *' : 'Cognome *'; }
			if (ent) { ent.style.display = isEnt ? '' : 'none'; }
		}
		kind.addEventListener('change', sync);
		sync();
	})();

	/* Livelli di socio: righe dinamiche nome + base + quota + attivo */
	$$('.asem-levels').forEach(function (wrap) {
		var rows = $('.asem-levels-rows', wrap), seq = 0;
		var BASES = JSON.parse(wrap.getAttribute('data-bases') || '{}');
		var INIT = JSON.parse(wrap.getAttribute('data-rows') || '[]');
		function add(r) {
			r = r || {};
			var n = 'level[' + (seq++) + ']';
			var row = el('div', { style: 'border:1px solid #ccd0d4;border-radius:6px;padding:8px;margin:6px 0;background:#fff' });
			row.appendChild(el('input', { type: 'hidden', name: n + '[id]', value: r.id || '' }));
			row.appendChild(el('input', { type: 'text', name: n + '[name]', value: r.name || '', placeholder: 'Nome del livello', maxlength: '80', 'class': 'regular-text', style: 'margin-right:10px' }));
			var base = el('select', { name: n + '[base_type]', style: 'margin-right:10px' });
			Object.keys(BASES).forEach(function (k) { var o = el('option', { value: k, text: BASES[k] }); if ((r.base || 'ordinary') === k) { o.selected = true; } base.appendChild(o); });
			row.appendChild(base);
			var fl = el('label', { style: 'margin-right:10px' });
			fl.appendChild(document.createTextNode('Quota € '));
			fl.appendChild(el('input', { type: 'text', name: n + '[fee]', value: r.fee || '', placeholder: 'predefinita', size: '9', inputmode: 'decimal' }));
			row.appendChild(fl);
			var vl = el('label', { style: 'margin-right:10px' });
			vl.appendChild(document.createTextNode('Voto '));
			var vs = el('select', { name: n + '[votes]' });
			[['1', 'sì'], ['0', 'no']].forEach(function (o) { var op = el('option', { value: o[0], text: o[1] }); if ((r.votes === false ? '0' : '1') === o[0]) { op.selected = true; } vs.appendChild(op); });
			vl.appendChild(vs);
			row.appendChild(vl);
			var al = el('label', { style: 'margin-right:10px' });
			var act = el('input', { type: 'checkbox', name: n + '[active]', value: '1' });
			if (r.active !== false) { act.checked = true; }
			al.appendChild(act); al.appendChild(document.createTextNode(' attivo'));
			row.appendChild(al);
			if (r.used) { row.appendChild(el('span', { 'class': 'description', text: 'ha dei soci' })); row.appendChild(document.createTextNode(' ')); }
			var rm = el('button', { type: 'button', 'class': 'button-link-delete', text: 'Togli' });
			rm.addEventListener('click', function () { row.parentNode.removeChild(row); });
			row.appendChild(rm);
			rows.appendChild(row);
		}
		$$('[data-add]', wrap).forEach(function (b) { b.addEventListener('click', function () { add({}); }); });
		INIT.forEach(add);
	});

	/* Cassa per più persone: chi paga e, per ognuno, eventi, corsi e quote; un solo totale e un solo resto */
	(function () {
		var dataEl = $('#asem-group-data');
		if (!dataEl) { return; }
		var G = JSON.parse(dataEl.textContent);
		var box = $('#asem-g-people'), blocks = [], seq = 0;
		var payerSel = $('#asem-g-payer'), addSel = $('#asem-g-add-person');
		G.people.forEach(function (p) { addSel.appendChild(el('option', { value: String(p.id), text: p.label })); });

		function money(s) { return parseMoney(s) || 0; }
		function fee(item, type) { return type === 'guest' ? item.guest_fee : item.fee; }
		function total() {
			var t = 0;
			blocks.forEach(function (b) { b.lines.forEach(function (l) { t += money(l.amount); }); });
			return t;
		}
		function refreshTotal() {
			var t = total(), acc = $('#asem-g-account').value, cash = G.accountTypes[acc] === 'cash' && t > 0;
			$('#asem-g-total').textContent = eur(t);
			$('#asem-g-cash').style.display = cash ? '' : 'none';
			if (!cash) { return; }
			var tend = $('#asem-g-tendered'), got = parseMoney(tend.value), out = $('#asem-g-change'), quick = $('#asem-g-quick');
			quick.innerHTML = '';
			var q = [t]; [500, 1000, 2000, 5000, 10000, 20000].forEach(function (x) { if (x >= t && q.indexOf(x) < 0) { q.push(x); } });
			q.slice(0, 4).forEach(function (v) {
				var b = el('button', { type: 'button', 'class': 'button', text: v === t ? 'Esatto' : eur(v).replace(',00', '') });
				b.addEventListener('click', function () { tend.value = plain(v); refreshTotal(); });
				quick.appendChild(b);
			});
			if (got == null) { out.className = ''; out.textContent = ''; return; }
			if (got < t) { out.className = 'asem-neg'; out.textContent = 'Mancano ' + eur(t - got); return; }
			var rest = got - t, parts = [], D = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];
			D.forEach(function (d) { var k = Math.floor(rest / d); if (k > 0) { parts.push(k + ' × ' + eur(d)); rest -= k * d; } });
			out.className = 'asem-ok'; out.textContent = 'Resto da dare: ' + eur(got - t) + (parts.length ? ' (' + parts.join(' · ') + ')' : '');
		}

		function addLine(b, l) { b.lines.push(l); render(); }
		function render() {
			box.innerHTML = '';
			blocks.forEach(function (b, i) {
				var n = 'people[' + i + ']';
				var card = el('div', { 'class': 'asem-card', style: 'margin:8px 0' });
				var head = el('h3', { text: b.label + (b.type === 'guest' ? ' (ospite)' : '') });
				var rm = el('button', { type: 'button', 'class': 'button-link-delete', text: ' Togli', style: 'margin-left:10px' });
				rm.addEventListener('click', function () { blocks.splice(i, 1); render(); });
				head.appendChild(rm); card.appendChild(head);
				if (b.isNew) {
					card.appendChild(el('input', { type: 'hidden', name: n + '[new]', value: '1' }));
					[['first', 'Nome', b.first], ['last', 'Cognome', b.last], ['phone', 'Cellulare', b.phone]].forEach(function (f) {
						var inp = el('input', { type: 'text', name: n + '[' + f[0] + ']', value: f[2] || '', placeholder: f[1], size: '14', required: 'required' });
						inp.addEventListener('input', function () { b[f[0]] = inp.value; b.label = ((b.first || '') + ' ' + (b.last || '')).trim() || 'Nuovo ospite'; });
						card.appendChild(inp); card.appendChild(document.createTextNode(' '));
					});
					var host = el('select', { name: n + '[host]' });
					host.appendChild(el('option', { value: '', text: 'ospite di chi paga' }));
					G.people.filter(function (p) { return p.type !== 'guest'; }).forEach(function (p) { var o = el('option', { value: String(p.id), text: 'ospite di ' + p.label }); if (String(p.id) === String(b.host || '')) { o.selected = true; } host.appendChild(o); });
					host.addEventListener('change', function () { b.host = host.value; });
					card.appendChild(host);
				} else {
					card.appendChild(el('input', { type: 'hidden', name: n + '[id]', value: String(b.id) }));
					if (b.ctx && b.ctx.suspended) { card.appendChild(el('p', { 'class': 'asem-warn', text: 'Socio sospeso (inattivo): puoi pagargli un evento, non un corso né la quota.' })); }
					else if (b.ctx && b.ctx.needs_membership && !b.ctx.is_guest && !b.ctx.is_founder) { card.appendChild(el('p', { 'class': 'asem-warn', text: 'Tessera non valida: puoi pagargli un evento; per un corso serve prima la ' + (b.ctx.fee_name || 'Quota associativa').toLowerCase() + '.' })); }
				}
				b.lines.forEach(function (l, j) {
					var m = n + '[lines][' + j + ']';
					var row = el('div', { 'class': 'asem-line' });
					row.appendChild(el('span', { 'class': 'asem-line-title', text: l.title }));
					['kind', 'session_id', 'activity_id', 'month', 'title', 'for'].forEach(function (k) { row.appendChild(el('input', { type: 'hidden', name: m + '[' + k + ']', value: l[k] == null ? '' : String(l[k]) })); });
					var amt = el('input', { type: 'text', name: m + '[amount]', inputmode: 'decimal', value: l.amount, size: '8' });
					amt.addEventListener('input', function () { l.amount = amt.value; refreshTotal(); });
					row.appendChild(amt); row.appendChild(document.createTextNode(' € '));
					var x = el('button', { type: 'button', 'class': 'button button-link-delete', text: 'Rimuovi' });
					x.addEventListener('click', function () { b.lines.splice(j, 1); render(); });
					row.appendChild(x); card.appendChild(row);
				});
				var bar = el('p', { 'class': 'asem-addbar' });
				var evSel = el('select'); evSel.appendChild(el('option', { value: '', text: '+ Evento…' }));
				G.events.forEach(function (e, k) { evSel.appendChild(el('option', { value: String(k), text: e.label + ' — ' + eur(fee(e, b.type)) })); });
				evSel.addEventListener('change', function () {
					var e = G.events[parseInt(evSel.value, 10)]; if (!e) { return; }
					addLine(b, { kind: 'event', title: e.label, session_id: e.session_id, activity_id: e.activity_id, amount: plain(fee(e, b.type)) });
				});
				var coSel = el('select'); coSel.appendChild(el('option', { value: '', text: '+ Corso (mese in corso)…' }));
				G.courses.forEach(function (c, k) { coSel.appendChild(el('option', { value: String(k), text: c.name + ' — ' + eur(fee(c, b.type)) })); });
				coSel.addEventListener('change', function () {
					var c = G.courses[parseInt(coSel.value, 10)]; if (!c) { return; }
					var lf = b.ctx && b.ctx.lesson_fees && b.ctx.lesson_fees[c.id] ? b.ctx.lesson_fees[c.id][G.month] : null; /* corso a lezioni */
					var tf = lf != null ? lf : b.ctx && b.ctx.trial_fees ? b.ctx.trial_fees[c.id] : null; /* prova fatta questo mese: si paga da quel giorno */
					addLine(b, { kind: 'course', title: c.name + ' · ' + G.month, activity_id: c.id, month: G.month, amount: plain(tf != null ? tf : (b.isNew ? (b.type === 'guest' ? c.part_guest : c.part) : fee(c, b.type))) }); /* persona nuova: primo mese in proporzione, se il corso lo prevede */
				});
				bar.appendChild(evSel); bar.appendChild(document.createTextNode(' ')); bar.appendChild(coSel);
				if (!b.isNew && b.ctx && b.ctx.is_member && !b.ctx.is_founder && G.cats.membership) {
					var mb = el('button', { type: 'button', 'class': 'button', text: '+ Quota associativa' });
					mb.addEventListener('click', function () { addLine(b, { kind: 'membership', title: (b.ctx && b.ctx.fee_name) || 'Quota associativa', amount: plain(b.ctx && b.ctx.membership_fee != null ? b.ctx.membership_fee : G.membershipFee) }); });
					bar.appendChild(document.createTextNode(' ')); bar.appendChild(mb);
				}
				if (!b.isNew && b.ctx && ((b.ctx.dues && b.ctx.dues.length) || (b.ctx.bookings && b.ctx.bookings.length))) {
					var db = el('button', { type: 'button', 'class': 'button', text: 'Carica quanto dovuto' });
					db.addEventListener('click', function () { loadDues(b); });
					bar.appendChild(document.createTextNode(' ')); bar.appendChild(db);
				}
				card.appendChild(bar);
				box.appendChild(card);
			});
			refreshTotal();
		}

		function loadDues(b) {
			(b.ctx.dues || []).forEach(function (d) { b.lines.push({ kind: 'course', title: d.name + ' · ' + d.month, activity_id: d.activity_id, month: d.month, amount: plain(d.amount) }); });
			(b.ctx.bookings || []).forEach(function (e) { b.lines.push({ kind: 'event', title: e.label, session_id: e.session_id, activity_id: e.activity_id, 'for': e.person_id || '', amount: plain(e.amount) }); });
			b.ctx.dues = []; b.ctx.bookings = [];
			render();
		}

		function addPerson(id, autofill, src) {
			if (blocks.some(function (b) { return !b.isNew && b.id === id; })) { return; }
			var info = G.people.filter(function (p) { return p.id === id; })[0]; if (!info && src && src.selectedOptions && src.selectedOptions[0]) { info = { id: id, label: src.selectedOptions[0].text.replace(/ — quota .*$/, ''), type: src.selectedOptions[0].getAttribute('data-type') || '' }; } if (!info) { return; }
			var b = { id: id, label: info.label, type: info.type, lines: [], ctx: null, key: ++seq };
			blocks.push(b); render();
			var fd = new FormData();
			fd.append('action', 'asem_person_context'); fd.append('nonce', G.nonce); fd.append('person_id', String(id)); fd.append('date', $('input[name="date"]').value);
			fetch(G.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); }).then(function (res) {
				if (!res.success || !res.data.person) { return; }
				b.ctx = res.data;
				if (autofill) {
					if (b.ctx.needs_membership && !b.ctx.suspended && !b.ctx.is_guest && !b.ctx.is_founder && G.cats.membership) { b.lines.push({ kind: 'membership', title: (b.ctx.fee_name || 'Quota associativa') + (b.ctx.membership ? ' ' + b.ctx.membership.year : ''), amount: plain(b.ctx.membership_fee != null ? b.ctx.membership_fee : G.membershipFee) }); }
					loadDues(b);
				} else { render(); }
			});
		}

		payerSel.addEventListener('change', function () { var id = parseInt(payerSel.value, 10); if (id) { addPerson(id, true, payerSel); } });
		addSel.addEventListener('change', function () { var id = parseInt(addSel.value, 10); if (id) { addPerson(id, false, addSel); } addSel.value = ''; });
		$('#asem-g-add-guest').addEventListener('click', function () { blocks.push({ isNew: true, label: 'Nuovo ospite', type: 'guest', lines: [], key: ++seq }); render(); });
		$('#asem-g-account').addEventListener('change', refreshTotal);
		$('#asem-g-tendered').addEventListener('input', refreshTotal);
		$('form.asem-group').addEventListener('submit', function (e) {
			var t = total();
			if (!payerSel.value) { e.preventDefault(); window.alert('Scegli chi paga.'); return; }
			if (!blocks.length || t <= 0 || blocks.some(function (b) { return b.lines.some(function (l) { return !(money(l.amount) > 0); }); })) { e.preventDefault(); window.alert('Aggiungi almeno una voce e inserisci un importo valido per ognuna.'); return; }
			if (G.accountTypes[$('#asem-g-account').value] === 'cash') {
				var got = parseMoney($('#asem-g-tendered').value);
				if (got != null && got < t) { e.preventDefault(); window.alert('I contanti ricevuti non bastano.'); }
			}
		});
		render();
	})();

	/* Calcolatrice del resto: dove si incassa in contanti (conto di tipo cassa) si scrive quanto si è ricevuto e dice il resto */
	$$('[data-asem-change]').forEach(function (wrap) {
		var types = JSON.parse(wrap.getAttribute('data-types') || '{}');
		var income = wrap.getAttribute('data-income');
		income = income ? JSON.parse(income) : null;
		var box = $('.asem-cashbox', wrap), tendered = $('.asem-tendered', wrap), out = $('.asem-change-out', wrap), quick = $('.asem-quick', wrap);
		var amountEl = $('[name="amount"]', wrap), acc = $('[name="account_id"]', wrap), cat = $('[name="category_id"]', wrap);
		var DEN = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];
		var fixedFee = wrap.getAttribute('data-fee');
		var guestIds = JSON.parse(wrap.getAttribute('data-guest-ids') || '[]');
		var personEl = $('[name="person_id"]', wrap), newEl = $('[name="new_first_name"]', wrap), payEl = $('[name="pay"]', wrap);
		function due() {
			if (fixedFee === null) { return parseMoney(amountEl.value) || 0; }
			if (payEl && !payEl.checked) { return 0; }
			var chosen = personEl && personEl.options ? personEl.options[personEl.selectedIndex] : null; /* con la ricerca l'ospite si riconosce dal tipo scritto nella voce */
			var guest = (newEl && newEl.value.trim() !== '') || (personEl && guestIds.indexOf(parseInt(personEl.value, 10)) > -1) || (chosen && chosen.getAttribute('data-type') === 'guest');
			return parseInt(guest ? wrap.getAttribute('data-guest-fee') : fixedFee, 10) || 0;
		}
		function active() {
			return types[acc.value] === 'cash' && due() > 0 && (!income || !cat || income.indexOf(parseInt(cat.value, 10)) > -1);
		}
		function refresh() {
			var on = active(); // a scomparsa: compare solo se si incassa in contanti e c'e' un importo
			box.style.display = on ? '' : 'none';
			if (!on) { return; }
			var t = due(), got = parseMoney(tendered.value);
			quick.innerHTML = '';
			var q = [t]; [500, 1000, 2000, 5000, 10000, 20000].forEach(function (x) { if (x >= t && q.indexOf(x) < 0) { q.push(x); } });
			q.slice(0, 4).forEach(function (v) {
				var b = el('button', { type: 'button', 'class': 'button', text: v === t ? 'Esatto' : eur(v).replace(',00', '') });
				b.addEventListener('click', function () { tendered.value = plain(v); refresh(); });
				quick.appendChild(b);
			});
			if (got == null) { out.className = 'asem-change-out description'; out.textContent = 'Scrivi quanto ti hanno dato.'; return; }
			if (got < t) { out.className = 'asem-change-out asem-neg'; out.textContent = 'Mancano ' + eur(t - got); return; }
			var rest = got - t, parts = [];
			DEN.forEach(function (d) { var k = Math.floor(rest / d); if (k > 0) { parts.push(k + ' × ' + eur(d)); rest -= k * d; } });
			out.className = 'asem-change-out asem-ok';
			out.textContent = 'Resto da dare: ' + eur(got - t) + (parts.length ? ' (' + parts.join(' · ') + ')' : '');
		}
		[amountEl, acc, cat, tendered, personEl, newEl, payEl].forEach(function (x) { if (x) { x.addEventListener('input', refresh); x.addEventListener('change', refresh); } });
		var form = wrap.closest('form');
		if (form) {
			form.addEventListener('submit', function (e) {
				var got = parseMoney(tendered.value);
				if (active() && got != null && got < due()) { e.preventDefault(); window.alert('I contanti ricevuti non bastano.'); }
			});
		}
		refresh();
	});

	/* Incasso multi-voce con calcolo del resto */
	var dataEl = $('#asem-income-data');
	if (!dataEl) { return; }
	var D = JSON.parse(dataEl.textContent);
	var form = $('form.asem-income');
	var box = $('#asem-lines');
	var lines = [], seq = 0, ctx = null;
	var DENOMS = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

	/* Avviso «il socio ha già la tessera»: il modello arriva già tradotto da PHP (con {anno}); se manca, resta l'italiano */
	function dupNote(year) {
		var t = D.txt || {}, ath = isAthlete();
		if (year) { return ((ath && t.dup_year_ath) || t.dup_year || '⚠ il socio ha già la tessera {anno}: togli questa voce per salvare l\'incasso').replace('{anno}', function () { return year; }); }
		return (ath && t.dup_ath) || t.dup || '⚠ il socio ha già la tessera: togli questa voce per salvare l\'incasso';
	}
	/* Chi incassa è un tesserato sportivo (non socio): avviso e pulsante parlano di tesseramento */
	function isAthlete() { return !!(ctx && ctx.person && ctx.person.type === 'athlete'); }
	function feeButton() {
		var b = $('#asem-add-membership'), t = D.txt || {};
		if (b) { b.textContent = isAthlete() ? (t.add_ath || '+ Quota di tesseramento') : (t.add || '+ Quota associativa'); }
	}
	function catByKind(kind) { return D.categories.filter(function (c) { return c.kind === kind; })[0]; }
	/* cambio di mese: l'importo in proporzione vale solo per il primo mese; un importo corretto a mano non si tocca */
	function moveMonth(l, d) {
		var of = function (m) { return l.byMonth ? (l.byMonth[m] == null ? null : l.byMonth[m]) : (m === l.partMonth ? l.part : l.full); };
		var old = l.part == null && !l.byMonth ? null : of(l.month);
		l.month = shiftMonth(l.month, d);
		if (old != null && of(l.month) != null && parseMoney(l.amount) === old) { l.amount = plain(of(l.month)); l.due = of(l.month); }
	}
	function addLine(l) { l.key = ++seq; if (l.kind === 'activity_fee' && l.due == null) { l.due = parseMoney(l.amount) || 0; } lines.push(l); render(); }

	function render() {
		box.innerHTML = '';
		lines.forEach(function (l, i) {
			var n = 'lines[' + i + ']';
			var row = el('div', { 'class': 'asem-line' });
			row.appendChild(el('span', { 'class': 'asem-line-title', text: l.title }));
			if (l.month) {
				var prev = el('button', { type: 'button', 'class': 'button button-small', text: '‹' });
				var next = el('button', { type: 'button', 'class': 'button button-small', text: '›' });
				prev.addEventListener('click', function () { moveMonth(l, -1); render(); });
				next.addEventListener('click', function () { moveMonth(l, 1); render(); });
				row.appendChild(prev); row.appendChild(el('span', { text: monthLabel(l.month) })); row.appendChild(next);
			}
			if (l.kind === 'membership') {
				var dup = lines.some(function (o, j) { return j < i && o.kind === 'membership'; }); // l'Incasso è di una sola persona: una seconda quota nello stesso incasso è un doppione
				row.appendChild(el('span', { 'class': 'description', text: dup ? dupNote(ctx && ctx.membership ? ctx.membership.year : '') : (l.note || 'tessera fino al ' + (D.yearEndText || '')) }));
			}
			var amt = el('input', { type: 'text', name: n + '[amount]', inputmode: 'decimal', value: l.amount, size: '8', 'aria-label': 'Importo' });
			var acc = el('span', { 'class': 'description asem-acc', text: '' });
			var descIn = null;
			function setAcc() {
				var a = parseMoney(l.amount) || 0, rest = (l.due || 0) - a - (parseMoney(l.discount) || 0);
				var isAcc = l.kind === 'activity_fee' && l.due > 0 && a > 0 && rest > 0;
				acc.textContent = isAcc ? ' acconto: resta ' + eur(rest) : '';
				if (descIn) { descIn.value = l.title + (isAcc ? ' (acconto)' : ''); }
			}
			amt.addEventListener('input', function () { l.amount = amt.value; setAcc(); update(); });
			row.appendChild(amt); row.appendChild(el('span', { text: '€' }));
			row.appendChild(acc);
			// Sconto, promozione o arrotondamento: la voce conta come pagata per intero anche se si incassa meno
			var disc = el('input', { type: 'text', name: n + '[discount]', inputmode: 'decimal', value: l.discount || '', size: '6', placeholder: 'sconto', 'aria-label': 'Sconto' });
			disc.addEventListener('input', function () {
				l.discount = disc.value;
				if (l.list == null) { l.list = parseMoney(l.amount) || 0; }
				var d = parseMoney(disc.value) || 0;
				l.amount = plain(Math.max(0, l.list - d));
				amt.value = l.amount; update();
			});
			var why = el('input', { type: 'text', name: n + '[discount_note]', value: l.discountNote || '', size: '16', placeholder: 'motivo (es. open day)', 'aria-label': 'Motivo dello sconto' });
			why.addEventListener('input', function () { l.discountNote = why.value; });
			var free = el('button', { type: 'button', 'class': 'button button-small', text: 'Gratis' });
			free.addEventListener('click', function () {
				if (l.list == null) { l.list = parseMoney(l.amount) || 0; }
				l.discount = plain(l.list); l.amount = plain(0); render();
			});
			row.appendChild(disc); row.appendChild(why); row.appendChild(free);
			[['category_id', l.category], ['activity_id', l.activity || ''], ['session_id', l.session || ''], ['for', l.person || ''], ['pays_self', l.paysSelf || ''], ['competence_month', l.month || ''], ['description', l.title]].forEach(function (p) {
				row.appendChild(el('input', { type: 'hidden', name: n + '[' + p[0] + ']', value: p[1] }));
			});
			descIn = row.lastChild; setAcc();
			var rm = el('button', { type: 'button', 'class': 'button button-link-delete', text: 'Rimuovi' });
			rm.addEventListener('click', function () { lines.splice(i, 1); render(); });
			row.appendChild(rm);
			box.appendChild(row);
		});
		update();
	}

	function total() { return lines.reduce(function (s, l) { return s + (parseMoney(l.amount) || 0); }, 0); }

	function update() {
		var t = total();
		$('#asem-total').textContent = eur(t);
		var cash = D.accountTypes[$('#asem-account').value] === 'cash' && t > 0;
		$('#asem-cash').style.display = cash ? '' : 'none';
		if (!cash) { return; }
		var tenderedEl = $('#asem-tendered');
		var tendered = parseMoney(tenderedEl.value);
		if (tendered == null) { tendered = t; }
		var quick = $('#asem-quick'); quick.innerHTML = '';
		var q = [t]; [500, 1000, 2000, 5000, 10000, 20000].forEach(function (x) { if (x >= t && q.indexOf(x) < 0) { q.push(x); } });
		q.slice(0, 4).forEach(function (v) {
			var b = el('button', { type: 'button', 'class': 'button', text: v === t ? 'Esatto' : eur(v).replace(',00', '') });
			b.addEventListener('click', function () { tenderedEl.value = plain(v); update(); });
			quick.appendChild(b);
		});
		var out = $('#asem-change');
		if (tendered < t) {
			out.className = 'asem-change asem-neg'; out.textContent = 'Mancano ' + eur(t - tendered);
		} else {
			var rest = tendered - t, parts = [];
			DENOMS.forEach(function (d) { var k = Math.floor(rest / d); if (k > 0) { parts.push(k + ' × ' + eur(d)); rest -= k * d; } });
			out.className = 'asem-change asem-ok';
			out.textContent = 'Resto da dare: ' + eur(tendered - t) + (parts.length ? ' (' + parts.join(' · ') + ')' : '');
		}
	}

	/* Voci: quota associativa, mensilità, altro */
	/* La quota va all'anno della tessera (segue l'anno sociale); negli ultimi giorni dell'anno si rinnova per l'anno dopo e l'anno in corso può essere in omaggio: lo decide il programma */
	function membershipLine(c) {
		var plan = ctx && ctx.membership;
		var until = (ctx && ctx.membership_until) || D.yearEndText || '';
		var note = ctx && ctx.membership_has ? dupNote(plan.year) : plan ? 'tessera ' + plan.year + ' fino al ' + until + (plan.free ? ' · ' + plan.free + ' in omaggio' : '') : 'tessera fino al ' + until;
		return { title: ((ctx && ctx.fee_name) || 'Quota associativa') + (plan ? ' ' + plan.year : ''), category: c.id, kind: 'membership', amount: plain(ctx && ctx.membership_fee != null ? ctx.membership_fee : D.membershipFee), note: note };
	}
	$('#asem-add-membership').addEventListener('click', function () {
		var c = catByKind('membership'); if (!c) { return; }
		addLine(membershipLine(c));
	});

	var actSel = $('#asem-add-activity-select'), otherSel = $('#asem-add-other-select');
	D.categories.forEach(function (c) { otherSel.appendChild(el('option', { value: c.id, text: c.name })); });
	function fillActivities() {
		actSel.innerHTML = '';
		actSel.appendChild(el('option', { value: '', text: '+ Mensilità attività…' }));
		var mine = {};
		(ctx && ctx.activities || []).forEach(function (a) { mine[a.id] = a; });
		var ordered = D.activities.slice().sort(function (a, b) { return (mine[b.id] ? 1 : 0) - (mine[a.id] ? 1 : 0); });
		ordered.forEach(function (a) { actSel.appendChild(el('option', { value: a.id, text: a.name + (mine[a.id] ? ' ✓ iscritto' : '') })); });
	}
	actSel.addEventListener('change', function () {
		var id = parseInt(actSel.value, 10); actSel.value = ''; if (!id) { return; }
		var a = D.activities.filter(function (x) { return x.id === id; })[0];
		var c = catByKind('activity_fee'); if (!a || !c) { return; }
		var mine = (ctx && ctx.activities || []).filter(function (x) { return x.id === id; })[0];
		var month = mine ? mine.month : $('#asem-date').value.substr(0, 7);
		var part = ctx && ctx.trial_fees ? ctx.trial_fees[id] : null; /* primo mese in proporzione */
		var by = ctx && ctx.lesson_fees ? ctx.lesson_fees[id] : null; /* corso a lezioni: ogni mese ha il suo importo */
		if (by && !mine && by[month] != null) { part = by[month]; }
		addLine({ title: a.name, category: c.id, kind: 'activity_fee', activity: a.id, byMonth: by, month: month, part: mine || a.lessons ? null : part, partMonth: month, full: ctx && ctx.is_guest ? (a.guest_fee == null ? a.fee : a.guest_fee) : a.fee, amount: plain(mine ? (by && by[month] != null ? by[month] : mine.fee) : (part == null ? a.fee : part)) });
	});
	otherSel.addEventListener('change', function () {
		var id = parseInt(otherSel.value, 10); otherSel.value = ''; if (!id) { return; }
		var c = D.categories.filter(function (x) { return x.id === id; })[0];
		if (c) { addLine({ title: c.name, category: c.id, kind: c.kind, amount: '' }); }
	});

	/* Contributi di eventi a cui la persona è prenotata (e non ha ancora pagato) */
	var bookSel = $('#asem-add-booking-select');
	function fillBookings() {
		bookSel.innerHTML = '';
		bookSel.appendChild(el('option', { value: '', text: '+ Contributo evento…' }));
		(ctx && ctx.bookings || []).forEach(function (b, i) { bookSel.appendChild(el('option', { value: String(i), text: b.label + ' — ' + eur(b.amount) })); });
		(ctx && ctx.covered || []).forEach(function (b, i) { bookSel.appendChild(el('option', { value: 'c' + i, text: b.label + ' — ' + eur(b.amount) })); }); /* a carico di chi ha prenotato: solo se vuole pagare chi partecipa */
		bookSel.disabled = !(ctx && ((ctx.bookings && ctx.bookings.length) || (ctx.covered && ctx.covered.length)));
	}
	bookSel.addEventListener('change', function () {
		var pick = bookSel.value;
		if (pick.charAt(0) === 'c' && ctx && ctx.covered && ctx.covered[parseInt(pick.slice(1), 10)]) {
			bookSel.value = '';
			var cv = ctx.covered[parseInt(pick.slice(1), 10)], cc = catByKind('activity_fee');
			if (cc && window.confirm(cv.confirm)) { addLine({ title: cv.label, category: cc.id, kind: 'activity_fee', activity: cv.activity_id, session: cv.session_id, paysSelf: 1, amount: plain(cv.amount) }); }
			return;
		}
		var i = parseInt(bookSel.value, 10); bookSel.value = ''; if (isNaN(i) || !ctx || !ctx.bookings[i]) { return; }
		var b = ctx.bookings[i], c = catByKind('activity_fee'); if (!c) { return; }
		addLine({ title: b.label, category: c.id, kind: 'activity_fee', activity: b.activity_id, session: b.session_id, person: b.person_id || '', amount: plain(b.amount) });
	});

	var autofilled = false, autoPid = null;
	/* Con qualunque operazione di cassa su una persona con la tessera non valida, la quota associativa si inserisce da sola (si può togliere) */
	function autoMembership() {
		var mc = catByKind('membership');
		if (!mc || !ctx || !ctx.person || autoPid === ctx.person.id) { return; }
		autoPid = ctx.person.id;
		if (ctx.needs_membership && !ctx.membership_has && !ctx.suspended && !ctx.is_guest && !ctx.is_founder && !lines.some(function (l) { return l.kind === 'membership'; })) { addLine(membershipLine(mc)); }
	}
	/* Dal pulsante "Incassa": le voci dovute si inseriscono da sole, con gli importi mancanti */
	function autofillDues() {
		if (autofilled || !D.autofill || !ctx) { return; }
		autofilled = true;
		var c = catByKind('activity_fee');
		if (!c) { return; }
		(ctx.dues || []).forEach(function (d) {
			addLine({ title: d.name, category: c.id, kind: 'activity_fee', activity: d.activity_id, month: d.month, amount: plain(d.amount) });
		});
		(ctx.bookings || []).forEach(function (b) {
			addLine({ title: b.label, category: c.id, kind: 'activity_fee', activity: b.activity_id, session: b.session_id, person: b.person_id || '', amount: plain(b.amount) });
		});
	}

	/* Persona scelta: tessera, attività a cui è iscritta, mese da pagare */
	function loadContext() {
		var pid = $('#asem-person-select').value, info = $('#asem-person-info');
		ctx = null; feeButton(); fillActivities(); fillBookings(); info.textContent = ''; info.className = 'asem-info';
		if (!pid) { return; }
		var fd = new FormData();
		fd.append('action', 'asem_person_context'); fd.append('nonce', D.nonce); fd.append('person_id', pid); fd.append('date', $('#asem-date').value);
		fetch(D.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); }).then(function (res) {
			if (!res.success || !res.data.person) { return; }
			ctx = res.data; feeButton(); fillActivities(); fillBookings(); autoMembership(); autofillDues();
			var txt = ctx.person.type_label;
			if (ctx.is_guest) { txt += ' · non è socio: paga solo le attività'; }
			else if (ctx.is_founder) { txt += ' · tessera sempre rinnovata'; }
			else if (ctx.suspended) { txt += ' · ⚠ socio sospeso (inattivo): riattivalo dalla sua scheda prima di incassare'; info.className = 'asem-info asem-info-warn'; }
			else if (ctx.needs_membership) { txt += ctx.membership_missing > 0 ? ' · ⚠ ' + (ctx.fee_name || 'Quota associativa').toLowerCase() + ' versata in parte (' + (ctx.membership_paid / 100).toFixed(2).replace('.', ',') + ' €): mancano ' + (ctx.membership_missing / 100).toFixed(2).replace('.', ',') + ' € per la tessera' : ' · ⚠ tessera non valida: serve la ' + (ctx.fee_name || 'Quota associativa').toLowerCase() + ''; info.className = 'asem-info asem-info-warn'; }
			else { txt += ' · tessera valida fino al ' + ctx.active_until.split('-').reverse().join('/'); }
			info.textContent = txt;
		});
	}
	$('#asem-person-select').addEventListener('change', loadContext);
	$('#asem-date').addEventListener('change', loadContext);
	if ($('#asem-person-select').value) { loadContext(); }

	/* Nuovo socio dal modulo di incasso: popup, senza lasciare la pagina né perdere le voci già inserite */
	var newBtn = $('#asem-new-person');
	if (newBtn) {
		newBtn.addEventListener('click', function () {
			var bg = el('div', { 'class': 'asem-modal-bg', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Nuovo socio' });
			var box = el('div', { 'class': 'asem-modal' });
			box.appendChild(el('h2', { text: 'Nuovo socio' }));
			var err = el('p', { 'class': 'asem-neg', text: '' });
			var fields = {};
			[['first_name', 'Nome', true], ['last_name', 'Cognome', true], ['email', 'Email (facoltativa)', false], ['phone', 'Cellulare (facoltativo)', false]].forEach(function (f) {
				var inp = el('input', { type: f[0] === 'email' ? 'email' : 'text', 'class': 'regular-text', autocomplete: 'off' });
				fields[f[0]] = inp;
				var lab = el('label', { text: f[1] + ' ' }); lab.appendChild(inp);
				box.appendChild(el('p')).appendChild(lab);
			});
			var type = null;
			type = el('select');
			type.appendChild(el('option', { value: 'ordinary', text: 'Socio' }));
			type.appendChild(el('option', { value: 'athlete', text: 'Tesserato sportivo (non socio)' }));
			if (D.guests) { type.appendChild(el('option', { value: 'guest', text: 'Ospite (non socio)' })); }
			var tl = el('label', { text: 'Tipo ' }); tl.appendChild(type);
			box.appendChild(el('p')).appendChild(tl);
			box.appendChild(err);
			var save = el('button', { type: 'button', 'class': 'button button-primary', text: 'Aggiungi e seleziona' });
			var cancel = el('button', { type: 'button', 'class': 'button', text: 'Annulla' });
			var bar = el('p'); bar.appendChild(save); bar.appendChild(document.createTextNode(' ')); bar.appendChild(cancel);
			box.appendChild(bar); bg.appendChild(box); document.body.appendChild(bg);
			fields.first_name.focus();
			function close() { if (bg.parentNode) { bg.parentNode.removeChild(bg); } }
			cancel.addEventListener('click', close);
			bg.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
			save.addEventListener('click', function () {
				var fd = new FormData();
				fd.append('action', 'asem_quick_person'); fd.append('nonce', D.nonce);
				Object.keys(fields).forEach(function (k) { fd.append(k, fields[k].value); });
				if (type) { fd.append('type', type.value); }
				save.disabled = true; err.textContent = '';
				fetch(D.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); }).then(function (res) {
					save.disabled = false;
					if (!res.success) { err.textContent = typeof res.data === 'string' ? res.data : 'Non è stato possibile aggiungere la persona.'; return; }
					var sel = $('#asem-person-select');
					sel.appendChild(el('option', { value: res.data.id, text: res.data.label }));
					sel.value = String(res.data.id);
					sel.dispatchEvent(new Event('change'));
					close();
				}, function () { save.disabled = false; err.textContent = 'Connessione non riuscita: riprova.'; });
			});
		});
	}

	/* Modalità di pagamento: propone il conto giusto */
	$('#asem-account').addEventListener('change', update);	$('#asem-tendered').addEventListener('input', update);

	form.addEventListener('submit', function (e) {
		var bad = !lines.length || lines.some(function (l) { return !(parseMoney(l.amount) > 0 || parseMoney(l.discount) > 0); });
		if (bad) { e.preventDefault(); window.alert('Aggiungi almeno una voce e inserisci un importo valido per ognuna.'); return; }
		if (D.accountTypes[$('#asem-account').value] === 'cash') {
			var t = parseMoney($('#asem-tendered').value);
			if (t != null && t < total()) { e.preventDefault(); window.alert('I contanti ricevuti non bastano.'); return; }
		}
		// Un solo invio: il secondo clic (o il doppio clic) non manda una seconda richiesta; il tasto si disattiva subito dopo.
		if (form.dataset.asemSent) { e.preventDefault(); return; }
		form.dataset.asemSent = '1';
		window.setTimeout(function () {
			Array.prototype.forEach.call(form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]'), function (b) { b.disabled = true; });
		}, 0);
	});
	window.addEventListener('pageshow', function (ev) { // tornando indietro con il tasto del browser il modulo torna usabile
		if (ev.persisted && form.dataset.asemSent) {
			delete form.dataset.asemSent;
			Array.prototype.forEach.call(form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]'), function (b) { b.disabled = false; });
		}
	});

	// Documenti: le foto si riducono sul telefono prima dell'invio (max 1600 px, JPEG): uno scontrino passa da pochi MB a ~300 KB.
	var MAX_SIDE = 1600;
	function shrink(file) {
		return new Promise(function (resolve) {
			if (!/^image\/(jpeg|png|webp)$/.test(file.type) || !window.createImageBitmap || !window.DataTransfer) { resolve(file); return; }
			window.createImageBitmap(file).then(function (bmp) {
				var scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
				if (scale === 1 && file.size < 1500000) { resolve(file); return; }
				var c = document.createElement('canvas');
				c.width = Math.round(bmp.width * scale); c.height = Math.round(bmp.height * scale);
				c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
				c.toBlob(function (blob) {
					if (!blob || blob.size >= file.size) { resolve(file); return; }
					resolve(new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg', lastModified: Date.now() }));
				}, 'image/jpeg', 0.82);
			}).catch(function () { resolve(file); });
		});
	}
	document.addEventListener('change', function (e) {
		var input = e.target;
		if (!input.classList || !input.classList.contains('asem-doc-input') || !input.files || !input.files.length) { return; }
		Promise.all(Array.prototype.map.call(input.files, shrink)).then(function (files) {
			if (window.DataTransfer) {
				var dt = new DataTransfer();
				files.forEach(function (f) { dt.items.add(f); });
				input.files = dt.files;
			}
			var cell = input.parentNode, info = cell.querySelector('.asem-doc-info');
			if (!info) { info = el('span', { 'class': 'asem-doc-info description' }); cell.appendChild(info); }
			var n = 0; $$('.asem-doc-input', input.form).forEach(function (i) { n += i.files.length; });
			info.textContent = n + (n === 1 ? ' file pronto' : ' file pronti');
		});
	});

	fillActivities();
	fillBookings();
	render();
})();

/* Tessera personalizzata: misure, immagine di sfondo facoltativa e posizionamento di logo, nome, numero, scadenza e QR trascinando */
(function () {
	var box = document.getElementById('asem-cardedit');
	if (!box) { return; }
	var img = document.getElementById('asem-cardedit-img');
	var idField = document.getElementById('asem-card-bg-id');
	var pick = document.getElementById('asem-cardbg-pick');
	var clear = document.getElementById('asem-cardbg-clear');
	var shape = document.getElementById('asem-card-shape');
	var wIn = document.getElementById('asem-card-w');
	var hIn = document.getElementById('asem-card-h');
	var frame;
	function field(f, n) { return document.querySelector('[name="layout[' + f + '][' + n + ']"]:not([type=hidden])') || document.querySelector('[name="layout[' + f + '][' + n + ']"]'); }
	function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
	function applyChip(chip) {
		var f = chip.getAttribute('data-f');
		chip.style.left = field(f, 'x').value + '%';
		chip.style.top = field(f, 'y').value + '%';
		if (f === 'qr' || f === 'logo') { chip.style.width = field(f, 'size').value + '%'; }
		else { chip.style.fontSize = field(f, 'size').value + 'cqw'; var c = field(f, 'color'); if (c) { chip.style.color = c.value; } }
		var sh = field(f, 'show');
		chip.style.opacity = sh && sh.checked ? '1' : '.3';
	}
	/* Misure: proporzioni e larghezza dell'anteprima seguono i centimetri scelti */
	function applySize() {
		var w = parseFloat(wIn.value), h = parseFloat(hIn.value);
		if (!(w > 0 && h > 0)) { return; }
		box.style.aspectRatio = w + '/' + h;
		box.style.maxWidth = Math.round(Math.min(640, w * 74.8)) + 'px';
	}
	if (wIn && hIn) {
		wIn.addEventListener('input', function () { if (shape) { shape.value = 'custom'; } applySize(); modeImage(); });
		hIn.addEventListener('input', function () { if (shape) { shape.value = 'custom'; } applySize(); modeImage(); });
	}
	if (shape) {
		shape.addEventListener('change', function () {
			var o = shape.options[shape.selectedIndex];
			if (o && o.getAttribute('data-w')) { wIn.value = o.getAttribute('data-w'); hIn.value = o.getAttribute('data-h'); applySize(); modeImage(); }
		});
	}
	/* Sfondo: con l'immagine la tessera è l'immagine; senza è quella generata dal sito (bianca, con i colori scelti) */
	function plain(on) {
		if (on) {
			box.classList.add('asem-plain');
			box.style.border = '2px solid ' + box.getAttribute('data-acc');
			box.style.borderTop = '8px solid ' + box.getAttribute('data-sec');
		} else {
			box.classList.remove('asem-plain');
			box.style.border = '1px solid #c3c4c7';
		}
	}
	Array.prototype.forEach.call(box.querySelectorAll('.asem-chip'), function (chip) {
		var f = chip.getAttribute('data-f');
		['x', 'y', 'size', 'color', 'show'].forEach(function (n) {
			var el = field(f, n);
			if (el) { el.addEventListener('input', function () { applyChip(chip); modeImage(); }); el.addEventListener('change', function () { applyChip(chip); modeImage(); }); }
		});
		chip.addEventListener('pointerdown', function (e) {
			e.preventDefault();
			chip.setPointerCapture(e.pointerId);
			var r = box.getBoundingClientRect();
			var startX = e.clientX, startY = e.clientY;
			var x0 = parseFloat(field(f, 'x').value), y0 = parseFloat(field(f, 'y').value);
			function move(ev) {
				var nx = clamp(x0 + (ev.clientX - startX) / r.width * 100, 0, 100);
				var ny = clamp(y0 + (ev.clientY - startY) / r.height * 100, 0, 100);
				field(f, 'x').value = nx.toFixed(1);
				field(f, 'y').value = ny.toFixed(1); modeImage();
				applyChip(chip);
			}
			function up() { chip.removeEventListener('pointermove', move); chip.removeEventListener('pointerup', up); }
			chip.addEventListener('pointermove', move);
			chip.addEventListener('pointerup', up);
		});
		applyChip(chip);
	});
	function modeImage() {
		var im = document.querySelector('input[name="card_mode"][value="image"]');
		if (im) { im.checked = true; }
	}
	/* wp.media si carica a fine pagina: si controlla al momento del clic, non all'avvio */
	if (pick) {
		pick.addEventListener('click', function (e) {
			e.preventDefault();
			if (!window.wp || !wp.media) { window.alert('La libreria media non è disponibile: ricarica la pagina.'); return; }
			if (!frame) {
				frame = wp.media({ title: 'Immagine della tessera', button: { text: 'Usa questa immagine' }, library: { type: 'image' }, multiple: false });
				frame.on('select', function () {
					var a = frame.state().get('selection').first().toJSON();
					idField.value = a.id;
					img.src = (a.sizes && a.sizes.large) ? a.sizes.large.url : a.url;
					img.style.display = 'block';
					plain(false);
					if (clear) { clear.style.display = ''; }
					modeImage();
				});
			}
			frame.open();
		});
	}
	if (clear) {
		clear.addEventListener('click', function (e) {
			e.preventDefault();
			idField.value = '0';
			img.removeAttribute('src');
			img.style.display = 'none';
			plain(true);
			clear.style.display = 'none';
		});
	}
})();

/* Il menu Associazione Semplice resta aperto su tutte le pagine del plugin (anche quelle di dettaglio e le schede nascoste) */
(function () {
	if (!/[?&]page=asem/.test(window.location.search)) { return; }
	var li = document.getElementById('toplevel_page_asem');
	if (!li) { return; }
	li.classList.remove('wp-not-current-submenu');
	li.classList.add('wp-has-current-submenu', 'wp-menu-open', 'current');
	var a = li.querySelector('a.menu-top');
	if (a) { a.classList.remove('wp-not-current-submenu'); a.classList.add('wp-has-current-submenu', 'wp-menu-open'); }
})();

/* Ricerca dei luoghi: Google chiama questa funzione quando il suo script è pronto (solo se l'ente ha acceso la funzione) */
window.asemPlacesInit = function () {
	if (!window.google || !google.maps || !google.maps.places) { return; }
	Array.prototype.slice.call(document.querySelectorAll('input[name="location"]')).forEach(function (el) {
		if (el.getAttribute('data-asem-place')) { return; }
		el.setAttribute('data-asem-place', '1');
		var ac = new google.maps.places.Autocomplete(el, { fields: ['name', 'formatted_address'] });
		el.addEventListener('keydown', function (e) { if (e.key === 'Enter' && document.querySelector('.pac-container .pac-item-selected')) { e.preventDefault(); } });
		ac.addListener('place_changed', function () {
			var p = ac.getPlace();
			if (p && p.name) { el.value = p.formatted_address && p.formatted_address.indexOf(p.name) !== 0 ? p.name + ', ' + p.formatted_address : (p.formatted_address || p.name); }
		});
	});
};

/* Schede in cima alla pagina: la scheda attiva si vede subito anche quando la riga scorre (telefono) */
(function () {
	'use strict';
	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.asem-tabs').forEach(function (bar) {
			var a = bar.querySelector('.nav-tab-active');
			if (a && bar.scrollWidth > bar.clientWidth) { bar.scrollLeft = Math.max(0, a.offsetLeft - (bar.clientWidth - a.offsetWidth) / 2); }
		});
	});
})();

/* Calendario delle date di un evento: toccando una data si apre la sua riga con le prenotazioni */
(function () {
	'use strict';
	function openTarget() {
		var h = window.location.hash;
		if (h.indexOf('#asem-sess-') !== 0) { return; }
		var d = document.getElementById(h.slice(1));
		if (d && d.tagName === 'DETAILS') { d.open = true; d.scrollIntoView({ block: 'start' }); }
	}
	document.addEventListener('DOMContentLoaded', openTarget);
	window.addEventListener('hashchange', openTarget);
})();

/* Modulo «Prenota»: scelto il socio, la casella del pacchetto dice quale pacchetto ha e quanti ingressi gli restano */
(function () {
	'use strict';
	document.addEventListener('change', function (ev) {
		var sel = ev.target;
		if (!sel || sel.name !== 'person_id' || !sel.form) { return; }
		var lab = sel.form.querySelector('.asem-use-pk');
		if (!lab) { return; }
		var map = {};
		try { map = JSON.parse(lab.getAttribute('data-packages') || '{}'); } catch (e) { map = {}; }
		var txt = lab.querySelector('span'), box = lab.querySelector('input');
		var pk = sel.value && map[sel.value] ? map[sel.value].split('|') : null;
		if (pk) {
			txt.textContent = 'usa ' + pk[0] + ' (' + pk[1] + ' rimasti)';
			box.disabled = false;
		} else {
			txt.textContent = sel.value ? 'nessun pacchetto attivo' : 'usa un pacchetto già pagato';
			box.checked = false;
			box.disabled = !!sel.value;
		}
	});
})();

/* Listini di eventi e corsi: il pulsante aggiunge una riga vuota, fino al limite scelto nelle Impostazioni */
(function () {
	'use strict';
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest ? ev.target.closest('.asem-pl-add') : null;
		if (!btn) { return; }
		ev.preventDefault();
		var box = btn.parentNode.previousElementSibling;
		if (!box || !box.classList.contains('asem-pl')) { return; }
		var rows = box.querySelectorAll('.asem-pl-row:not(.asem-pl-head)');
		var max = parseInt(box.getAttribute('data-max') || '30', 10);
		if (!rows.length || rows.length >= max) { if (rows.length >= max) { btn.disabled = true; } return; }
		var clone = rows[rows.length - 1].cloneNode(true);
		var idx = rows.length;
		clone.querySelectorAll('input').forEach(function (inp) {
			inp.name = inp.name.replace(/\[\d+\]/, '[' + idx + ']');
			if (inp.type === 'number') { inp.value = '1'; } else if (inp.type !== 'hidden' || /pl_key/.test(inp.name)) { inp.value = ''; }
			if (/pl_entries/.test(inp.name) && inp.type === 'hidden') { inp.value = '1'; }
		});
		box.appendChild(clone);
		var first = clone.querySelector('.asem-pl-name'); if (first) { first.focus(); }
		if (rows.length + 1 >= max) { btn.disabled = true; }
	});
})();

/* Impostazioni a sezioni richiudibili: un campo non valido in una sezione chiusa la apre; si ricorda quali sono aperte (facoltativo) */
(function () {
	'use strict';
	var key = 'asemSettingsOpen';
	function read() { try { return JSON.parse(window.localStorage.getItem(key) || 'null'); } catch (e) { return null; } }
	function write(v) { try { window.localStorage.setItem(key, JSON.stringify(v)); } catch (e) { /* senza memoria locale non cambia nulla */ } }
	document.addEventListener('DOMContentLoaded', function () {
		var all = Array.prototype.slice.call(document.querySelectorAll('details.asem-section[data-asem-section]'));
		if (!all.length) { return; }
		var saved = read();
		if (saved && saved.length) {
			all.forEach(function (d) { if (saved.indexOf(d.getAttribute('data-asem-section')) !== -1) { d.setAttribute('open', ''); } });
		}
		all.forEach(function (d) {
			d.addEventListener('toggle', function () {
				write(all.filter(function (x) { return x.open; }).map(function (x) { return x.getAttribute('data-asem-section'); }));
			});
		});
		document.addEventListener('invalid', function (e) {
			var d = e.target && e.target.closest ? e.target.closest('details') : null;
			if (d && !d.open) { d.open = true; }
		}, true);
	});
})();

/* Telefono: avvisi raccolti chiusi, schede con il segno che ce ne sono altre di lato, elenchi lunghi a blocchi di 20 («Mostra altri») */
(function () {
	'use strict';
	var phone = function () { return window.matchMedia && window.matchMedia('(max-width:782px)').matches; };

	function alertsClosed() {
		if (!phone()) { return; }
		Array.prototype.forEach.call(document.querySelectorAll('details.asem-alerts'), function (d) { d.removeAttribute('open'); });
	}

	function tabsHints() {
		Array.prototype.forEach.call(document.querySelectorAll('.asem-tabs'), function (nav) {
			var update = function () {
				var max = nav.scrollWidth - nav.clientWidth;
				nav.classList.toggle('asem-tabs-r', max > 4 && nav.scrollLeft < max - 4);
				nav.classList.toggle('asem-tabs-l', nav.scrollLeft > 4);
			};
			var cur = nav.querySelector('.nav-tab-active');
			if (phone() && cur && nav.scrollWidth > nav.clientWidth) { // la scheda aperta resta in vista
				nav.scrollLeft = Math.max(0, cur.offsetLeft - (nav.clientWidth - cur.offsetWidth) / 2);
			}
			nav.addEventListener('scroll', update, { passive: true });
			window.addEventListener('resize', update);
			update();
		});
	}

	function moreLists() {
		if (!phone()) { return; }
		var STEP = 20;
		Array.prototype.forEach.call(document.querySelectorAll('.asem-more'), function (box) {
			var items = box.tagName === 'TABLE' ? Array.prototype.slice.call(box.querySelectorAll('tbody > tr')) : Array.prototype.slice.call(box.children);
			if (items.length <= STEP + 5) { return; } // per pochi in più si mostra tutto
			var shown = STEP;
			items.forEach(function (it, i) { if (i >= shown) { it.hidden = true; } });
			var p = document.createElement('p');
			p.className = 'asem-more-btn';
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'button';
			var label = function () {
				var rest = items.length - shown;
				b.textContent = 'Mostra altri ' + Math.min(STEP, rest) + ' (ne restano ' + rest + ')';
			};
			b.addEventListener('click', function () {
				var to = Math.min(items.length, shown + STEP);
				for (var i = shown; i < to; i++) { items[i].hidden = false; }
				shown = to;
				if (shown >= items.length) { p.parentNode.removeChild(p); } else { label(); }
			});
			label();
			p.appendChild(b);
			box.parentNode.insertBefore(p, box.nextSibling);
		});
	}

	function start() { alertsClosed(); tabsHints(); moreLists(); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
}());

/* Fogli (<dialog class="asem-sheet">): si aprono dal pulsante con data-asem-sheet, si chiudono con «Chiudi», Esc o un clic fuori */
(function () {
	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	document.addEventListener('click', function (e) {
		var open = e.target.closest ? e.target.closest('[data-asem-sheet]') : null;
		if (open) {
			var d = document.getElementById(open.getAttribute('data-asem-sheet'));
			if (d && d.showModal) { d.showModal(); }
			return;
		}
		if (e.target.closest && e.target.closest('[data-asem-close]')) {
			var s = e.target.closest('dialog');
			if (s) { s.close(); }
			return;
		}
		if (e.target.tagName === 'DIALOG' && e.target.classList.contains('asem-sheet')) { e.target.close(); }
	});

	/* Lavori lunghi (LongJob::panel): con la pagina aperta si chiedono le tappe una dopo l'altra; «Annulla» ferma il lavoro */
	$$('.asem-longjob').forEach(function (box) {
		if (!window.ajaxurl) { return; }
		var bar = $('.asem-longjob-bar', box), msg = $('.asem-longjob-msg', box), btn = $('.asem-longjob-cancel', box), over = false;
		function show(d) {
			if (bar) { bar.value = d.percent; bar.textContent = d.percent + '%'; }
			if (msg) { msg.textContent = d.message; }
			if (d.status !== 'running') {
				over = true;
				box.setAttribute('data-asem-running', '0');
				if (btn) { btn.hidden = true; }
				var next = box.getAttribute('data-asem-done-url');
				if (d.status === 'finished' && next) { window.location.href = next; }
			}
		}
		function call(op, then) {
			var body = new FormData();
			body.append('action', 'asem_long_job'); body.append('what', box.getAttribute('data-asem-job') || ''); body.append('op', op); body.append('nonce', box.getAttribute('data-asem-nonce') || '');
			fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).then(function (j) {
				if (!j || !j.success) { over = true; if (msg) { msg.textContent = j && typeof j.data === 'string' ? j.data : (box.getAttribute('data-asem-retry') || ''); } return; }
				show(j.data);
				if (then) { then(j.data); }
			}).catch(function () {
				if (msg) { msg.textContent = box.getAttribute('data-asem-retry') || ''; }
				if (!over && op === 'run') { window.setTimeout(step, 5000); } // la rete è caduta: si riprova; intanto il lavoro va avanti con il cron
			});
		}
		function step() {
			if (over) { return; }
			call('run', function (d) { if (d.status === 'running') { window.setTimeout(step, d.busy ? 3000 : 300); } });
		}
		if (btn) {
			btn.addEventListener('click', function () {
				if (!window.confirm(box.getAttribute('data-asem-confirm') || '')) { return; }
				btn.disabled = true;
				call('cancel', null);
			});
		}
		if (box.getAttribute('data-asem-running') === '1') { step(); }
	});
}());
