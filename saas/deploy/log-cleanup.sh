#!/usr/bin/env bash
# Pulizia dei log del server (decisione del titolare del 10/12/2026): nessun log resta più di 90 giorni.
# Uso: log-cleanup.sh list|apply   (BASE = cartella del SaaS, di partenza ~/saas; TODAY = AAAA-MM-GG, solo per le prove)
#  - archivi mensili dei log di accesso di cPanel: ~/logs/<dominio>[-ssl_log]-<Mese>-<AAAA>.gz, cancellati quando la loro riga
#    più vecchia possibile (l'ultimo giorno del mese prima) ha più di 90 giorni;
#  - statistiche AWStats: ~/tmp/awstats[/ssl]/awstats<MMAAAA>.<dominio>.txt, cancellate quando il primo giorno del mese ha
#    più di 90 giorni;
#  - ~/logs/php.error.log e BASE/shared/storage/logs/cron.log, che crescono senza fine: ogni giorno il file si sposta in
#    <file>-<DA>-<A>.gz (DA = giorno della riga più vecchia possibile) e quelli con DA oltre 90 giorni si cancellano;
#  - ~/logs/supporto-queue.log (sì del titolare del 10/12/2026): stesse regole, ma copia e svuota invece di spostare,
#    perché chi lo scrive lo tiene aperto (spostandolo continuerebbe a scrivere nel file ruotato).
# Tocca SOLO file normali (mai link) di quelle tre cartelle, con quei nomi. «list» non cambia niente. «apply» lavora solo se
# c'è il file BASE/shared/.pulizia-log-accesa (lo crea l'azione pulizia-log-esegui, dopo la prova). Nell'uscita solo nomi
# di file e numeri, mai il contenuto. Gli altri log di demo e portale non si toccano.
set -euo pipefail
MODE="${1:?list|apply}"
BASE="${BASE:-$HOME/saas}"
DAYS=90
TODAY="${TODAY:-$(TZ=Europe/Rome date +%F)}"
CUTOFF="$(date -d "$TODAY - $DAYS days" +%F)"
LOGS="$HOME/logs"; STATS="$HOME/tmp/awstats"; APPLOGS="$BASE/shared/storage/logs"
FLAG="$BASE/shared/.pulizia-log-accesa"
case "$MODE" in
  list) ;;
  apply) [ -f "$FLAG" ] || { echo "pulizia dei log spenta: nessun file toccato"; exit 0; } ;;
  *) echo "modo sconosciuto: $MODE" >&2; exit 2 ;;
esac

removed=0; kept=0; rotated=0; bytes=0
inside() { # il file sta davvero nella cartella (nessun link, nessun ../)
  local dir real
  dir="$(cd "$2" 2>/dev/null && pwd -P)" || return 1
  real="$(cd "$(dirname "$1")" && pwd -P)/$(basename "$1")"
  [ -f "$1" ] && [ ! -L "$1" ] && [ "$(dirname "$real")" = "$dir" ]
}
drop() { # file cartella motivo
  inside "$1" "$2" || { echo "SALTATO (fuori dalla cartella o non è un file): $(basename "$1")"; return 0; }
  local size; size="$(stat -c %s "$1")"
  echo "cancella $(basename "$1") ($size byte): $3"
  removed=$((removed + 1)); bytes=$((bytes + size))
  [ "$MODE" = apply ] && rm -f -- "$1"
  return 0
}
month_num() { case "$1" in Jan) echo 01;; Feb) echo 02;; Mar) echo 03;; Apr) echo 04;; May) echo 05;; Jun) echo 06;;
  Jul) echo 07;; Aug) echo 08;; Sep) echo 09;; Oct) echo 10;; Nov) echo 11;; Dec) echo 12;; *) return 1;; esac; }

# 1) archivi mensili dei log di accesso
if [ -d "$LOGS" ]; then
  for f in "$LOGS"/*.gz; do
    [ -e "$f" ] || continue
    n="$(basename "$f")"
    if [[ "$n" =~ ^.+-([A-Z][a-z]{2})-([0-9]{4})\.gz$ ]] && m="$(month_num "${BASH_REMATCH[1]}")"; then
      oldest="$(date -d "${BASH_REMATCH[2]}-$m-01 - 1 day" +%F)"
      if [[ "$oldest" < "$CUTOFF" ]]; then drop "$f" "$LOGS" "accessi dal $oldest"; else kept=$((kept + 1)); fi
    fi
  done
fi

# 2) statistiche AWStats, un file per mese e dominio
for d in "$STATS" "$STATS/ssl"; do
  [ -d "$d" ] || continue
  for f in "$d"/awstats*.txt; do
    [ -e "$f" ] || continue
    n="$(basename "$f")"
    if [[ "$n" =~ ^awstats(0[1-9]|1[0-2])([0-9]{4})\..+\.txt$ ]]; then
      first="${BASH_REMATCH[2]}-${BASH_REMATCH[1]}-01"
      if [[ "$first" < "$CUTOFF" ]]; then drop "$f" "$d" "statistiche dal $first"; else kept=$((kept + 1)); fi
    fi
  done
done

# 3) log senza rotazione: si spostano una volta al giorno, poi valgono le stesse regole
rotate() { # file cartella [copia]
  local f="$1" dir="$2" how="${3:-sposta}" n last from p mod
  n="$(basename "$f")"
  # L'ultima rotazione si legge prima di cancellare quelle vecchie: da lì parte la riga più vecchia del file attuale.
  last="$(ls -1 "$dir/$n"-*.gz 2>/dev/null | sed -nE 's#.*-([0-9]{8})\.gz$#\1#p' | sort | tail -1 || true)"
  # file ruotati: <nome>-<DA>-<A>.gz
  for p in "$dir/$n"-*.gz; do
    [ -e "$p" ] || continue
    if [[ "$(basename "$p")" =~ ^${n//./\\.}-([0-9]{8})-([0-9]{8})\.gz$ ]]; then
      from="$(date -d "${BASH_REMATCH[1]}" +%F)"
      if [[ "$from" < "$CUTOFF" ]]; then drop "$p" "$dir" "righe dal $from"; else kept=$((kept + 1)); fi
    fi
  done
  inside "$f" "$dir" && [ -s "$f" ] || return 0
  [ "$last" = "${TODAY//-/}" ] && return 0
  # Riga più vecchia possibile: il giorno dell'ultima rotazione, o la più vecchia tra nascita e ultima modifica del file.
  if [ -n "$last" ]; then from="$last"; else
    from="$(stat -c %W "$f")"; mod="$(stat -c %Y "$f")"
    { [ "$from" -gt 0 ] && [ "$from" -lt "$mod" ]; } || from="$mod"
    from="$(date -d "@$from" +%Y%m%d)"
  fi
  echo "ruota $n ($(stat -c %s "$f") byte) in $n-$from-${TODAY//-/}.gz"
  rotated=$((rotated + 1))
  if [ "$MODE" = apply ]; then
    if [ "$how" = copia ]; then
      # Copia e svuota sul posto: il file resta lo stesso per chi lo ha aperto.
      ( umask 077; cp -- "$f" "$dir/$n-$from-${TODAY//-/}" )
      : > "$f"
    else
      mv -- "$f" "$dir/$n-$from-${TODAY//-/}"
      ( umask 077; : > "$f" )
    fi
    gzip -9 "$dir/$n-$from-${TODAY//-/}"
  fi
  return 0
}
[ -d "$LOGS" ] && rotate "$LOGS/php.error.log" "$LOGS"
[ -d "$LOGS" ] && rotate "$LOGS/supporto-queue.log" "$LOGS" copia
[ -d "$APPLOGS" ] && rotate "$APPLOGS/cron.log" "$APPLOGS"

echo "RIEPILOGO ($MODE, limite $DAYS giorni, dal $CUTOFF): cancellati $removed file ($bytes byte); ruotati $rotated; tenuti $kept"
