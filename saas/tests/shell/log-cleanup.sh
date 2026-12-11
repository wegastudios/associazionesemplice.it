#!/usr/bin/env bash
# Prova saas/deploy/log-cleanup.sh su una cartella finta (nessun server): cosa cancella, cosa tiene, rotazione, interruttore.
set -euo pipefail
S="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../deploy" && pwd)/log-cleanup.sh"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
export HOME="$T/home" BASE="$T/home/saas" TODAY=2027-03-15
mkdir -p "$HOME/logs" "$HOME/tmp/awstats/ssl" "$BASE/shared/storage/logs" "$T/fuori"
fail=0
ok() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: atteso '$3', trovato '$2'"; fail=1; fi; }
mk() { printf 'riga\n' | gzip > "$1"; }
names() { ( cd "$HOME" && find logs tmp saas -type f -o -type l | sort | tr '\n' ' ' ); }

# 1) Archivi di accesso e AWStats (oggi 15/3/2027, limite 14/12/2026).
for n in sito.it-Nov-2026.gz sito.it-ssl_log-Dec-2026.gz sito.it-Jan-2027.gz _wildcard_.sito.it-Feb-2027.gz; do mk "$HOME/logs/$n"; done
for n in awstats112026.sito.it.txt awstats122026.sito.it.txt ssl/awstats122026.sito.it.txt awstats012027.sito.it.txt; do echo x > "$HOME/tmp/awstats/$n"; done
echo "non toccare" > "$HOME/logs/supporto-queue.log"; echo y > "$HOME/logs/demo-reset.log"; echo z > "$HOME/tmp/awstats/awstats.sito.it.conf"
mk "$T/fuori/altro-Jan-2020.gz"; ln -s "$T/fuori/altro-Jan-2020.gz" "$HOME/logs/link-Jan-2020.gz" 2>/dev/null || true
# Senza link veri (Windows) la prova del link non vale: si toglie.
[ -L "$HOME/logs/link-Jan-2020.gz" ] || rm -f "$HOME/logs/link-Jan-2020.gz"
LINK="$( [ -L "$HOME/logs/link-Jan-2020.gz" ] && echo link || true)"

before="$(names)"
out="$(bash "$S" list)"
ok "list non cambia niente" "$(names)" "$before"
ok "list: archivi di novembre e dicembre, AWStats di novembre e dicembre" "$(echo "$out" | grep -c '^cancella')" "5"
out="$(bash "$S" apply)"
ok "apply senza interruttore non tocca niente" "$(names)" "$before"
ok "e lo dice" "$out" "pulizia dei log spenta: nessun file toccato"

: > "$BASE/shared/.pulizia-log-accesa"
bash "$S" apply > /dev/null
ok "archivi: tenuti gennaio e febbraio" "$(ls "$HOME/logs" | grep -E 'sito.it' | tr '\n' ' ')" "_wildcard_.sito.it-Feb-2027.gz sito.it-Jan-2027.gz "
ok "AWStats: tenuti gennaio e il file .conf" "$(cd "$HOME/tmp/awstats" && find . -type f | sort | tr '\n' ' ')" "./awstats.sito.it.conf ./awstats012027.sito.it.txt "
ok "link e file fuori dalla cartella intatti" "$(ls "$T/fuori") $LINK" "altro-Jan-2020.gz $LINK"
ok "log della demo intatto" "$(cat "$HOME/logs/demo-reset.log")" "y"
ok "supporto-queue.log copiato e svuotato" "$(ls "$HOME/logs" | grep -c '^supporto-queue.log-[0-9]\{8\}-20270315.gz$') $(stat -c %s "$HOME/logs/supporto-queue.log")" "1 0"
ok "nella copia le righe di prima" "$(gzip -dc "$HOME"/logs/supporto-queue.log-*-20270315.gz)" "non toccare"

# 2) Rotazione (oggi 20/1/2027): il file nasce ora ma è stato scritto l'1/11/2026, che vale come riga più vecchia.
export TODAY=2027-01-20
echo errore > "$HOME/logs/php.error.log"; echo giro > "$BASE/shared/storage/logs/cron.log"
touch -d 2026-11-01 "$HOME/logs/php.error.log"
out="$(bash "$S" apply)"
ok "php.error.log ruotato e svuotato" "$(ls "$HOME/logs" | grep -E '^php' | tr '\n' ' ')$(stat -c %s "$HOME/logs/php.error.log")" "php.error.log php.error.log-20261101-20270120.gz 0"
ok "cron.log ruotato" "$(ls "$BASE/shared/storage/logs" | grep -c '^cron.log-[0-9]\{8\}-20270120.gz$')" "1"
echo nuovo >> "$HOME/logs/php.error.log"
out="$out$(bash "$S" apply)"
ok "stesso giorno: nessuna seconda rotazione" "$(ls "$HOME/logs" | grep -c '^php.error.log-')" "1"
out="$out$(TODAY=2027-01-21 bash "$S" apply)"
ok "giorno dopo: parte dall'ultima rotazione" "$(ls "$HOME/logs" | grep -c '^php.error.log-20270120-20270121.gz$')" "1"
ok "righe dall'1/11 ancora entro 90 giorni" "$(ls "$HOME/logs" | grep -c '^php.error.log-20261101-')" "1"
out="$out$(TODAY=2027-04-20 bash "$S" apply)"
ok "righe dall'1/11 oltre 90 giorni: cancellato" "$(ls "$HOME/logs" | grep -c '^php.error.log-20261101-')" "0"
ok "righe dal 20/1 a 90 giorni: tenuto" "$(ls "$HOME/logs" | grep -c '^php.error.log-20270120-')" "1"
out="$out$(TODAY=2027-04-21 bash "$S" apply)"
ok "righe dal 20/1 oltre 90 giorni: cancellato" "$(ls "$HOME/logs" | grep -c '^php.error.log-20270120-')" "0"
# Copia e svuota: il file resta lo stesso (chi lo scrive lo tiene aperto).
exec 9>>"$HOME/logs/supporto-queue.log"; echo prima >&9
inode="$(stat -c %i "$HOME/logs/supporto-queue.log")"
out="$out$(TODAY=2027-04-22 bash "$S" apply)"
echo dopo >&9; exec 9>&-
ok "supporto-queue.log: stesso file, scrive ancora lì" "$(stat -c %i "$HOME/logs/supporto-queue.log") $(cat "$HOME/logs/supporto-queue.log")" "$inode dopo"
ok "supporto-queue.log: copia del giorno" "$(gzip -dc "$HOME"/logs/supporto-queue.log-*-20270422.gz)" "prima"
ok "nell'uscita niente contenuto" "$(echo "$out" | grep -c 'errore\|giro\|nuovo')" "0"
exit $fail
