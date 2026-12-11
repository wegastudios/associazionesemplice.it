#!/usr/bin/env bash
# Prova di cron_ensure di saas/deploy/remote.sh con un «crontab» finto (11/12/2026: il 10/12 il vecchio modo ha cancellato
# le righe del portale). La funzione si estrae da remote.sh e si esegue davvero (bash -euo pipefail, come il rilascio).
# Casi: aggiunge la propria riga e tiene le altre; riga già presente = nessuna scrittura; lettura fallita = nessuna
# scrittura; lettura vuota su installazione già avviata = nessuna scrittura; primo rilascio senza crontab = scrive;
# rilettura diversa = rimette la copia.
set -euo pipefail
REMOTE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../deploy" && pwd)/remote.sh"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0
ok() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: atteso '$3', trovato '$2'"; fail=1; fi; }

FN="$T/fn.sh"
awk '/^cron_ensure\(\) \{/{p=1} p{print} p && /^\}/{exit}' "$REMOTE" > "$FN"
grep -q 'crontab "\$new"' "$FN" || { echo "FAIL: cron_ensure non trovata in remote.sh"; exit 1; }

# crontab finto: il contenuto sta in $T/spool; FAKE_READ=errore|vuoto|ok, FAKE_WRITE=ok|storto.
mkdir -p "$T/bin"
cat > "$T/bin/crontab" <<'F'
#!/usr/bin/env bash
S="$FAKE_SPOOL"
if [ "${1:-}" = "-l" ]; then
    case "${FAKE_READ:-ok}" in
        errore) echo "crontab: errore di lettura finto" >&2; exit 1 ;;
        nessuno) [ -f "$S" ] || { echo "no crontab for utente" >&2; exit 1; } ;;
        vuoto) exit 0 ;;
    esac
    [ -f "$S" ] && cat "$S"; exit 0
fi
echo "$(date +%s)" >> "$S.scritture"
if [ "${FAKE_WRITE:-ok}" = storto ] && [ ! -f "$S.storto" ]; then : > "$S.storto"; echo "riga storta" > "$S"; exit 0; fi
cp "$1" "$S"
F
chmod +x "$T/bin/crontab"
export PATH="$T/bin:$PATH" FAKE_SPOOL="$T/spool"
writes() { if [ -f "$T/spool.scritture" ]; then grep -c . "$T/spool.scritture"; else echo 0; fi; }
run() { BASE="$T/base" bash -euo pipefail -c "source '$FN'; cron_ensure \"\$1\" \"\$2\"" _ "$1" "$2"; }
mkdir -p "$T/base/shared" "$T/base/releases/a" "$T/base/releases/b"

printf '%s\n' "47 10 * * * portale/bin/cron.php" "*/5 * * * * portale/bin/mail-outbox.php" "*/5 * * * * portale/bin/saas-outbox.php" "23 4 * * * portale/bin/log-prune.php" > "$T/spool"
run "schedule:run" "* * * * * cd x && php artisan schedule:run" > /dev/null
ok "aggiunge la riga e tiene le 4 del portale" "$(grep -c . "$T/spool") $(grep -c portale "$T/spool")" "5 4"
case "$(uname -s)" in MINGW*|MSYS*|CYGWIN*) echo "salto permessi (Windows)" ;; *) ok "copia di prima, permessi 600" "$(stat -c %a "$T"/base/shared/crontab/prima-*.txt | head -1)" "600" ;; esac
run "schedule:run" "* * * * * cd x && php artisan schedule:run" > /dev/null
ok "riga già presente: nessuna nuova scrittura" "$(writes)" "1"

before="$(cat "$T/spool")"
FAKE_READ=errore run "log-cleanup.sh" "17 4 * * * log-cleanup.sh" > /dev/null 2>&1
ok "lettura fallita: non tocca il crontab" "$(cat "$T/spool")|$(writes)" "$before|1"
FAKE_READ=vuoto run "log-cleanup.sh" "17 4 * * * log-cleanup.sh" > /dev/null 2>&1
ok "lettura vuota su installazione avviata: non tocca" "$(cat "$T/spool")|$(writes)" "$before|1"

FAKE_WRITE=storto run "log-cleanup.sh" "17 4 * * * log-cleanup.sh" > /dev/null 2>&1
ok "rilettura diversa: rimessa la copia di prima" "$(cat "$T/spool")" "$before"

rm -rf "$T/base/releases/b" "$T/spool" "$T/spool.scritture"
FAKE_READ=nessuno run "schedule:run" "* * * * * cd x && php artisan schedule:run" > /dev/null
ok "primo rilascio senza crontab: scrive la riga" "$(cat "$T/spool")" "* * * * * cd x && php artisan schedule:run"
exit $fail
