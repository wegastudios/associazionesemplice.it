#!/bin/bash
# Aggiunge (o sostituisce) UNA riga del crontab senza mai perdere le altre.
# Uso: crontab-ensure.sh MARCATORE RIGA [REGEX_DA_SOSTITUIRE]
#   MARCATORE: espressione (grep) che riconosce la riga già presente: se c'è, non si fa nulla.
#   RIGA: la riga completa da aggiungere.  REGEX_DA_SOSTITUIRE: righe vecchie da togliere prima di aggiungere (per esempio un'altra ora).
# Sicurezze (il 10-11/12/2026 un «( crontab -l; echo RIGA ) | crontab -» con lettura vuota cancellò tutte le altre righe):
#   - legge il crontab in un file e RIFIUTA di scrivere se la lettura fallisce (salvo «no crontab for»);
#   - RIFIUTA di scrivere se la lettura è vuota su un'installazione già avviata (esiste ~/logs/portale-cron.log), salvo CRONTAB_ALLOW_EMPTY=1;
#   - copia di sicurezza in ~/crontab-copie/ prima di ogni scrittura;
#   - scrive da file, rilegge e confronta: se non coincide ripristina la copia ed esce con errore.
set -u
MARK="${1:?marcatore}"; LINE="${2:?riga}"; OLD="${3:-}"
DIR="${HOME}/crontab-copie"; mkdir -p "$DIR"
T="$(mktemp)"; E="$(mktemp)"; N="$(mktemp)"; R="$(mktemp)"
trap 'rm -f "$T" "$E" "$N" "$R"' EXIT
if ! crontab -l > "$T" 2> "$E"; then
	if grep -qi "no crontab for" "$E"; then : > "$T"; else
		echo "crontab: lettura non riuscita ($(head -c 120 "$E")): non scrivo nulla." >&2; exit 1
	fi
fi
if ! grep -q '[^[:space:]]' "$T" && [ -f "${HOME}/logs/portale-cron.log" ] && [ "${CRONTAB_ALLOW_EMPTY:-0}" != 1 ]; then
	echo "crontab: lettura vuota ma l'installazione è già avviata: non scrivo nulla (CRONTAB_ALLOW_EMPTY=1 per forzare)." >&2; exit 1
fi
if grep -q -e "$MARK" "$T"; then
	exit 0 # già a posto
fi
cp "$T" "$DIR/crontab-$(date +%Y%m%d-%H%M%S)-$$.txt"
if [ -n "$OLD" ]; then grep -v -e "$OLD" "$T" > "$N" || true; else cp "$T" "$N"; fi
grep -q -F -x -e "$LINE" "$N" || printf '%s\n' "$LINE" >> "$N"
crontab "$N"
crontab -l > "$R" 2>/dev/null
if ! cmp -s "$N" "$R"; then
	crontab "$T"; echo "crontab: dopo la scrittura il contenuto non coincide: ripristinata la copia." >&2; exit 1
fi
