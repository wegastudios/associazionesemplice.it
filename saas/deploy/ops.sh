#!/usr/bin/env bash
# Gira sul server (sub-account cPanel), lanciato dal workflow «SaaS · manutenzione server» via SSH.
# Uso: ops.sh <diagnosi|chiave-catalogo|percorso-pgdump|ciclo-vita|prova-cancellazione|catalogo|catalogo-abbonati|bozza-listino|accendi-ciclo-vita|spegni-cancellazione|pubblica-catalogo|soci-in-vendita|spegni-avvisi|conta-fotografie|sblocca-utente|cancellazioni|permessi-backup|interruttori|variabili|verifica-registro|indici-registro|formato-dry-run|coda|avvisa-catalogo|imposta-segreto-proxy|copie-env|pulisci-copie-env|permessi-db|ripristina-permessi|misure|db-proprieta|revoca-gruppo|revoca-gruppo-esegui|copia-permessi|ripristina-copia-permessi|permessi-portale|permessi-portale-esegui|db-connection-limit-60|db-connection-limit-off|demo-accendi-funzioni|demo-spegni-funzioni|demo-azzera|prova-crea-associazione|prova-area-soci|prova-sottodominio|prova-sottodominio-togli|jolly-area-soci|accendi-funzioni|spegni-funzioni|accendi-ai-propria|spegni-ai-propria|accendi-ai-prova|spegni-ai-prova> [cartella-bin-postgresql]
#
# Il log del workflow è pubblico: ogni stato reale della produzione (variabili, interruttori, permessi, coda, cancellazioni, ciclo di vita, ...) va su file shared/<azione>-<AAAAMMGGTHHMMSS>.txt (600, ultimi 5 per azione); nel log solo esito e «salvato in <percorso>».
# Azioni fisse e limitate (non è una shell remota):
#   diagnosi          sola lettura: stato (impostata/vuota) delle variabili che contano, client PostgreSQL presenti, ultimi errori
#   chiave-catalogo   se SAAS_PORTAL_SIGNING_KEY è vuota genera il seme in shared/.env (permessi 600, copia del file prima),
#                     svuota la cache della configurazione e stampa SOLO kid e parte pubblica x. Il seme non si stampa mai.
#   variabili         sola lettura: STATO (mai il valore) delle variabili del .env e scelta EFFETTIVA dalla configurazione dell applicazione, su file shared/variabili-<data>.txt (600); nel log solo «salvato in»; commenti in riga del .env letti come vuoti
#   db-proprieta      sola lettura (solo SELECT sul catalogo, ruolo owner): inventario di proprietari, ruoli di gruppo, privilegi, default privileges, RLS; su file, nel log solo «salvato in»
#   permessi-portale  prova (saas:db:narrow-portal --dry-run, nessuna scrittura); permessi-portale-esegui porta i permessi diretti del portale all elenco, solo con SAAS_DB_NARROW_PORTAL acceso, in una transazione; uscita solo su file, nel log «salvato in», «fatto» o «da rivedere»
#   revoca-gruppo     prova (saas:db:revoke-group --dry-run, nessuna scrittura); revoca-gruppo-esegui la esegue davvero, ma solo con SAAS_DB_REVOKE_GROUP acceso; uscita solo su file, nel log «salvato in»
#   copia-permessi    sola lettura: copia di tutti i permessi (saas:db:grants-copy) in shared/copia-permessi-<data>.sql (600, ultimi 5), prima di una revoca;
#                     ripristina-copia-permessi rimette i permessi dall ultima copia (con la connessione del proprietario). Nel log solo «salvato in» o i conteggi
#   pulizia-log       prova della pulizia dei log del server oltre 90 giorni (deploy/log-cleanup.sh list); pulizia-log-esegui la accende e la fa
#   copie-env         sola lettura: elenca cosa cancellerebbe la rotazione delle copie shared/.env.bak-<data> (massimo 2, nessuna oltre 7 giorni)
#   pulisci-copie-env applica la rotazione una volta e accende quella automatica; cancella SOLO .env.bak-<14 cifre>, mai il .env
#   percorso-pgdump   imposta SAAS_PG_DUMP e SAAS_PG_RESTORE nella cartella indicata, solo se è la versione 16
set -euo pipefail
ACTION="${1:?azione}"; ARG="${2:-}"
BASE="${SAAS_BASE:-$HOME/saas}"
# Le azioni «demo-…» lavorano SOLO sulla demo (~/saas-demo), mai sulla produzione.
case "$ACTION" in demo-*) BASE="$HOME/saas-demo" ;; esac
PHP="${SAAS_PHP:-/usr/local/bin/php}"
ENVFILE="$BASE/shared/.env"
[ -f "$ENVFILE" ] || { echo "Manca $ENVFILE." >&2; exit 1; }

# --- lettura del .env: inizio (testata in saas/tests/shell/ops-variabili.sh) ---
# Come il caricatore del .env: tra virgolette il valore arriva alla virgoletta di chiusura; senza virgolette finisce al
# primo « #» (commento in riga) e, se comincia con #, la riga è solo un commento e il valore è vuoto.
env_value() { # legge dall'ingresso il valore grezzo e stampa quello vero
  local v=""
  IFS= read -r v || true
  v="${v#"${v%%[![:space:]]*}"}"
  if [[ "$v" =~ ^\"([^\"]*)\" ]]; then v="${BASH_REMATCH[1]}"
  elif [[ "$v" =~ ^\'([^\']*)\' ]]; then v="${BASH_REMATCH[1]}"
  else
    v="${v%%[[:space:]]#*}"
    [[ "$v" == \#* ]] && v=""
    v="${v%"${v##*[![:space:]]}"}"
    v="${v#[\"\']}"; v="${v%[\"\']}"
  fi
  printf '%s\n' "$v"
}
get() { grep -E "^$1=" "$ENVFILE" | tail -1 | cut -d= -f2- | env_value || true; }
# --- lettura del .env: fine ---

# --- rotazione delle copie del .env: inizio (testata in saas/tests/shell/ops-env-bak.sh) ---
# Copie fatte da set_var: <env>.bak-<AAAAMMGGHHMMSS> (UTC). Se ne tengono al massimo 2 (le più recenti) e nessuna oltre 7 giorni:
# l'età si legge dal nome, non da mtime (cp -p conserva la data del .env). Tocca SOLO i file che combaciano con quel nome:
# mai il .env attivo, mai altri file della cartella. Le copie restano 600 (non si ricreano, si cancellano soltanto).
ENV_BAK_KEEP="${ENV_BAK_KEEP:-2}"; ENV_BAK_DAYS="${ENV_BAK_DAYS:-7}"
ROTATION_FLAG="$BASE/shared/.env-rotazione-copie"
env_bak_prune() { # list|delete: stampa i percorsi da cancellare e, con delete, li cancella
  local mode="$1" cutoff i=0 n f ts files=()
  cutoff="$(date -u -d "$ENV_BAK_DAYS days ago" +%Y%m%d%H%M%S)"
  for f in "$ENVFILE".bak-*; do
    ts="${f##*.bak-}"
    [ -f "$f" ] && [ ! -L "$f" ] && [[ "$ts" =~ ^[0-9]{14}$ ]] && files+=("$f")
  done
  for ((n = ${#files[@]} - 1; n >= 0; n--)); do  # dalla più recente (il nome si ordina come la data)
    f="${files[$n]}"; ts="${f##*.bak-}"; i=$((i + 1))
    if [ "$i" -gt "$ENV_BAK_KEEP" ] || [ "$ts" -lt "$cutoff" ]; then
      if [ "$mode" = delete ]; then rm -f -- "$f"; fi
      echo "$f"
    fi
  done
  return 0
}
# --- rotazione delle copie del .env: fine ---

set_var() { # nome valore: sostituisce la riga o la aggiunge; il file resta 600
  local name="$1" value="$2" tmp
  cp -p "$ENVFILE" "$ENVFILE.bak-$(date -u +%Y%m%d%H%M%S)"
  # Rotazione automatica solo dopo l'azione pulisci-copie-env (decisione del titolare): prima non cancella nulla.
  if [ -f "$ROTATION_FLAG" ]; then env_bak_prune delete >/dev/null; fi
  tmp="$(mktemp "$BASE/shared/.env.XXXXXX")"
  if grep -qE "^$name=" "$ENVFILE"; then
    awk -v n="$name" -v v="$value" 'BEGIN{FS=OFS="="} $1==n {print n "=" v; next} {print}' "$ENVFILE" > "$tmp"
  else
    cat "$ENVFILE" > "$tmp"; printf '%s=%s\n' "$name" "$value" >> "$tmp"
  fi
  chmod 600 "$tmp"; mv "$tmp" "$ENVFILE"
}

# Uscite con dettagli del server (versioni, impostazioni, ruoli, indirizzi): il log del workflow è pubblico, quindi finiscono
# in un file in shared/ con permessi 600 (umask 077) e nel log compare solo il percorso. Al massimo 5 file per azione.
newfile() { # prefisso: crea il file vuoto (600) e ne stampa il percorso
  local f="$BASE/shared/$1-$(date -u +%Y%m%dT%H%M%S).txt"
  ( umask 077; : > "$f" ); chmod 600 "$f"; echo "$f"
}
prune_files() { # prefisso: tiene i 5 file più recenti
  ls -1t "$BASE"/shared/"$1"-*.txt 2>/dev/null | tail -n +6 | while read -r old; do rm -f "$old"; done
}
FEATURES_ON="SAAS_CREDITS SAAS_LESSONS_BILLING SAAS_REFUNDS SAAS_FUNDS SAAS_VOLUNTEER_REFUNDS SAAS_LEDGER_ATTACHMENTS SAAS_PERSON_DELETE"
ACCOUNTING_ON="SAAS_DOUBLE_ENTRY SAAS_INCOME_ACCRUAL SAAS_REFUND_ACCRUAL SAAS_FUND_RULE SAAS_ACCOUNTING_VIEWS SAAS_MEMBER_SUSPENSION SAAS_FUND_WATCH"
onoff() { case "$1" in 1|true|on|yes) echo acceso ;; "") echo "non impostato" ;; *) echo spento ;; esac; }

# --- stato delle variabili: inizio (testata in saas/tests/shell/ops-variabili.sh) ---
# Mai il valore, salvo per i soli interruttori (true/false/0/1/on/off/yes/no) e per scelte note non segrete (local/remote, driver, ambiente).
VAR_BOOL='^(0|1|true|false|on|off|yes|no)$'
VAR_CHOICE='^(disable|allow|prefer|require|verify-ca|verify-full|local|remote|production|staging|testing|smtp|emailit|log|array|redis|database|file|apc|apcu|sync|pgsql|sftp|lax|strict|none)$'
var_state() { # tipo(bool|scelta|segreta) nome valore-già-letto
  local kind="$1" name="$2" val="$3"
  if [ -z "$val" ]; then
    if grep -qE "^$name=" "$ENVFILE" 2>/dev/null; then echo "$name = vuota"; else echo "$name = non impostata: vale il predefinito"; fi
    return 0
  fi
  case "$kind" in
    bool) if [[ "$val" =~ $VAR_BOOL ]]; then
            case "$val" in 1|true|on|yes) echo "$name = acceso/$val" ;; *) echo "$name = spento/$val" ;; esac
          else echo "$name = impostata"; fi ;;
    scelta) if [[ "$val" =~ $VAR_CHOICE ]]; then echo "$name = $val"; else echo "$name = impostata"; fi ;;
    *) echo "$name = impostata" ;;
  esac
}
db_host_class() { # solo il genere dell'host (mai il nome vero): vuoto, localhost, 127.0.0.1, ::1, socket, altro
  case "$1" in "") echo vuoto ;; localhost|127.0.0.1|::1) echo "$1" ;; /*) echo socket ;; *) echo altro ;; esac
}
# --- stato delle variabili: fine ---

refresh() { (cd "$BASE/current" && "$PHP" artisan config:clear >/dev/null && "$PHP" artisan optimize >/dev/null && echo "Cache della configurazione ricreata."); }

public_of_seed() { SEED="$1" "$PHP" -r '
  $seed = base64_decode(getenv("SEED"), true);
  if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) { fwrite(STDERR, "Seme non valido.\n"); exit(1); }
  $x = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))), "+/", "-_"), "=");
  echo "saas-" . substr(hash("sha256", $x), 0, 8) . "=" . $x . PHP_EOL;'; }

case "$ACTION" in
  diagnosi)
    # Stato delle variabili, percorsi, versioni dei client e righe del log vanno su file (il log del workflow è pubblico).
    F="$(newfile diagnosi)"
    {
      echo "== Variabili (solo stato) =="
      for v in SAAS_PORTAL_SIGNING_KEY SAAS_PORTAL_URL SAAS_PORTAL_PUBLIC_KEYS SAAS_BACKUP_PUBLIC_KEY SAAS_MASTER_KEY SAAS_KEY_SERVICE_URL SAAS_PG_DUMP SAAS_PG_RESTORE; do
        [ -n "$(get "$v")" ] && echo "$v = impostata" || echo "$v = VUOTA"
      done
      echo "SAAS_PG_DUMP = $(get SAAS_PG_DUMP)"; echo "SAAS_PG_RESTORE = $(get SAAS_PG_RESTORE)"
      echo "== Client PostgreSQL sul server =="
      for p in /usr/pgsql-*/bin/pg_dump /usr/lib/postgresql/*/bin/pg_dump /usr/local/pgsql*/bin/pg_dump "$HOME"/*/bin/pg_dump "$HOME"/bin/pg_dump "$(command -v pg_dump || true)"; do
        [ -n "$p" ] && [ -x "$p" ] && echo "$p -> $("$p" --version 2>&1 | head -1)"
      done
      echo "== Ultimi errori del log =="
      grep -hE "ERROR|CRITICAL" "$BASE/shared/storage/logs/"*.log 2>/dev/null | tail -8 | cut -c1-300 || true
    } > "$F" 2>&1 || true
    prune_files diagnosi
    echo "diagnosi: salvato in $F"
    ;;
  chiave-catalogo)
    current="$(get SAAS_PORTAL_SIGNING_KEY)"
    if [ -z "$current" ]; then
      seed="$("$PHP" -r 'echo base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));')"
      set_var SAAS_PORTAL_SIGNING_KEY "$seed"
      echo "Seme generato e salvato in shared/.env (non mostrato)."
      refresh
    else
      seed="$current"; echo "La chiave c'era già: non la cambio."
    fi
    echo "== Da fissare nel portale (kid=x) =="
    public_of_seed "$seed"
    ;;
  ciclo-vita)
    # Solo lettura: elenco di cosa cancellerebbero cancellazione e potatura del registro, verifica delle catene, tabelle nuove.
    # Gli elenchi (identificativi, partizioni) vanno su file; nel log solo esiti e stato acceso/spento.
    cd "$BASE/current"
    F="$(newfile ciclo-vita)"
    {
      echo "== Cancellazione dati (solo elenco) =="; "$PHP" artisan saas:portal:purge-expired --dry-run || true
      echo "== Registro: partizioni da cancellare (solo elenco) =="; "$PHP" artisan saas:audit:prune --dry-run || true
      echo "== Registro: verifica delle catene =="; "$PHP" artisan saas:audit:verify 2>/dev/null | tail -5 || true
      echo "== Tabelle nuove =="
      "$PHP" artisan tinker --execute='$m = 0; foreach (["core.org_notices", "audit.anchors"] as $t) { if (! DB::connection("pgsql")->selectOne("select to_regclass(?) is not null as ok", [$t])->ok) { $m++; } } echo $m === 0 ? "tabelle nuove: ok" : "tabelle nuove: ne mancano ".$m, PHP_EOL;' 2>/dev/null || true
      echo "== Interruttori =="
      for v in SAAS_PURGE_ENABLED SAAS_NOTICES_ENABLED SAAS_AUDIT_PRUNE_ENABLED; do echo "$v: $(onoff "$(get "$v")")"; done
    } > "$F" 2>&1 || true
    prune_files ciclo-vita
    echo "ciclo-vita: salvato in $F"
    ;;
  prova-cancellazione)
    # Crea un'associazione di prova, la cancella con il servizio vero e controlla che le altre restino identiche; poi verifica le catene.
    cd "$BASE/current"
    F="$(newfile prova-cancellazione)"; rc=0
    "$PHP" artisan saas:selftest:purge > "$F" 2>&1 || rc=$?
    prune_files prova-cancellazione
    [ "$rc" -eq 0 ] && echo "Prova di cancellazione: ok." || echo "Prova di cancellazione: FALLITA."
    echo "Uscita completa salvata in $F"
    { echo "== Registro: verifica delle catene =="; "$PHP" artisan saas:audit:verify 2>/dev/null | tail -5 || true; } >> "$F" 2>&1
    exit "$rc"
    ;;
  avvisa-catalogo)
    # Rimanda al portale l'avviso firmato «catalogo cambiato» per la revisione in vigore (non cambia il catalogo).
    cd "$BASE/current"
    F="$(newfile avvisa-catalogo)"; rc=0
    "$PHP" artisan saas:catalog:notify-portal > "$F" 2>&1 || rc=$?
    prune_files avvisa-catalogo
    [ "$rc" -eq 0 ] && echo "Avviso del catalogo: ok." || echo "Avviso del catalogo: FALLITO."
    echo "Uscita completa salvata in $F"
    exit "$rc"
    ;;
  catalogo)
    # Sola lettura: ultima revisione pubblicata e bozza (piani con versione, visibilità e operatori; pacchetti).
    cd "$BASE/current"
    "$PHP" artisan tinker --execute='
      $show = function (string $title, ?array $doc): void {
        echo "== {$title} ==", PHP_EOL;
        if ($doc === null) { echo "(nessuno)", PHP_EOL; return; }
        foreach ($doc["plans"] ?? [] as $p) { echo "piano ", $p["code"], " v", $p["plan_version"], " visibile=", $p["visible"] ? "si" : "no", " operatori=", $p["limits"]["operators"] ?? "?", " soci=", var_export($p["limits"]["members"] ?? null, true), PHP_EOL; }
        foreach ($doc["addons"] ?? [] as $a) { echo "addon ", $a["code"], " visibile=", $a["visible"] ? "si" : "no", PHP_EOL; }
        echo "terms.members: ", json_encode($doc["terms"]["members"] ?? null), PHP_EOL;
      };
      $rev = DB::connection("pgsql")->table("core.catalog_revisions")->orderByDesc("rev")->first(["rev", "document", "published_at"]);
      echo "Ultima revisione pubblicata: ", $rev === null ? "nessuna" : $rev->rev." del ".$rev->published_at, PHP_EOL;
      $show("Pubblicato", $rev === null ? null : json_decode($rev->document, true));
      $draft = DB::connection("pgsql")->table("core.catalog_draft")->first(["document", "updated_at"]);
      $show("Bozza (ultima modifica ".($draft->updated_at ?? "-").")", $draft === null ? null : json_decode($draft->document, true));
    '
    ;;
  catalogo-abbonati)
    # Solo produzione, sola lettura (richiesta di Audit, 10/12/2026): quante associazioni per ogni versione di piano, con
    # l associazione di prova contata a parte, e il pacchetto «Sito» nel catalogo pubblicato. Solo conteggi, nessun nome né id.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    cd "$BASE/current"
    "$PHP" artisan tinker --execute='
      $c = DB::connection("pgsql");
      $rev = $c->table("core.catalog_revisions")->orderByDesc("rev")->first(["rev", "document"]);
      $doc = $rev === null ? [] : json_decode($rev->document, true);
      echo "ABBONATI catalogo pubblicato: revisione ", $rev->rev ?? "nessuna", PHP_EOL;
      foreach ($doc["addons"] ?? [] as $a) { if ($a["code"] === "site") { echo "ABBONATI pacchetto site: visibile=", $a["visible"] ? "si" : "no", " prezzi=", json_encode($a["prices"] ?? null), PHP_EOL; } }
      $n = [];
      foreach ($c->table("core.orgs as o")->leftJoin("core.org_entitlements as e", "e.org_id", "=", "o.id")->whereNull("o.deleted_at")->get(["o.slug", "e.status", "e.claims"]) as $r) {
        $s = json_decode($r->claims ?? "[]", true)["subscription"] ?? [];
        $plan = $r->claims === null ? "senza abbonamento" : ($s["plan"] ?? "piano non indicato")."@".($s["plan_version"] ?? "?")." (".$r->status.")";
        $k = $plan.($r->slug === "prova-non-cliente" ? " [PROVA]" : "");
        $n[$k] = ($n[$k] ?? 0) + 1;
      }
      ksort($n);
      foreach ($n as $k => $v) { echo "ABBONATI ", $k, ": ", $v, PHP_EOL; }
    ' 2>&1 | grep -E "^ABBONATI|Error|Exception" | cut -c1-300
    ;;
  bozza-listino)
    # Rifà la bozza del catalogo dal listino di partenza (piani non ancora pubblicati e condizioni mancanti). NON pubblica:
    # la pubblicazione la fa la titolare dal pannello. Autore della bozza: la prima persona dello staff con ruolo admin.
    cd "$BASE/current"
    EMAIL="$("$PHP" artisan tinker --execute='echo DB::connection("pgsql")->table("core.platform_staff")->where("role", "admin")->whereNull("disabled_at")->orderBy("created_at")->value("email");' | tail -1)"
    [ -n "$EMAIL" ] || { echo "Nessuna persona admin nello staff." >&2; exit 1; }
    F="$(newfile bozza-listino)"; rc=0
    "$PHP" artisan saas:catalog:prepare-tiers "$EMAIL" > "$F" 2>&1 || rc=$?
    prune_files bozza-listino
    [ "$rc" -eq 0 ] && echo "Bozza del listino: ok." || echo "Bozza del listino: FALLITA."
    echo "Uscita completa salvata in $F"
    exit "$rc"
    ;;
  accendi-ciclo-vita)
    # Accende cancellazione notturna, avvisi email e potatura del registro (decisione scritta della titolare, 13/11/2026).
    for v in SAAS_PURGE_ENABLED SAAS_NOTICES_ENABLED SAAS_AUDIT_PRUNE_ENABLED; do set_var "$v" 1; done
    refresh
    F="$(newfile accendi-ciclo-vita)"
    for v in SAAS_PURGE_ENABLED SAAS_NOTICES_ENABLED SAAS_AUDIT_PRUNE_ENABLED; do echo "$v: $(onoff "$(get "$v")")"; done > "$F"
    prune_files accendi-ciclo-vita
    echo "accendi-ciclo-vita: eseguita."
    echo "accendi-ciclo-vita: salvato in $F"
    ;;
  spegni-cancellazione)
    # Spegne solo la cancellazione notturna dei dati scaduti (avvisi e potatura del registro restano come sono).
    set_var SAAS_PURGE_ENABLED 0
    refresh
    F="$(newfile spegni-cancellazione)"
    echo "SAAS_PURGE_ENABLED: $(onoff "$(get SAAS_PURGE_ENABLED)")" > "$F"
    prune_files spegni-cancellazione
    echo "spegni-cancellazione: eseguita."
    echo "spegni-cancellazione: salvato in $F"
    ;;
  pubblica-catalogo)
    # Pubblica la bozza del catalogo come revisione successiva (decisione scritta della titolare, 13/11/2026). Autore: la
    # prima persona admin dello staff. Il portale legge la nuova revisione da sé.
    cd "$BASE/current"
    "$PHP" artisan tinker --execute='
      $id = DB::connection("pgsql")->table("core.platform_staff")->where("role", "admin")->whereNull("disabled_at")->orderBy("created_at")->value("id");
      if ($id === null) { echo "Nessuna persona admin nello staff.", PHP_EOL; exit(1); }
      $rev = app(App\Modules\Piattaforma\Catalogo\CatalogPublisher::class)->publish((string) $id, "Listino a tre piani, pacchetti soci e vincoli per piano");
      echo "Pubblicata la revisione ", $rev, PHP_EOL;
    '
    ;;
  soci-in-vendita)
    # Mette in vendita «500 soci in più» e «1.000 soci in più» e pubblica (richiesta scritta della titolare, 13/11/2026).
    cd "$BASE/current"
    "$PHP" artisan tinker --execute='
      $id = DB::connection("pgsql")->table("core.platform_staff")->where("role", "admin")->whereNull("disabled_at")->orderBy("created_at")->value("id");
      if ($id === null) { echo "Nessuna persona admin nello staff.", PHP_EOL; exit(1); }
      $p = app(App\Modules\Piattaforma\Catalogo\CatalogPublisher::class);
      $d = $p->draft();
      $n = 0;
      foreach ($d["addons"] as $i => $a) { if (in_array($a["code"], ["members_500", "members_1000"], true)) { $d["addons"][$i]["visible"] = true; $n++; } }
      if ($n !== 2) { echo "Pacchetti soci non trovati.", PHP_EOL; exit(1); }
      $p->saveDraft($d, (string) $id);
      echo "Pubblicata la revisione ", $p->publish((string) $id, "Pacchetti soci in vendita sulla Grande"), PHP_EOL;
    '
    ;;
  conta-fotografie)
    # Solo lettura: per ogni associazione, quante fotografie del libro soci ha, se la sua chiave c'è e se è cancellata.
    # Serve prima di cifrare le fotografie (una associazione senza chiave o già cancellata, con fotografie, va trattata a parte).
    # L elenco per associazione va su file; nel log solo i conteggi.
    cd "$BASE/current"
    F="$(newfile conta-fotografie)"
    "$PHP" artisan tinker --execute='
      $o = DB::connection("pgsql_owner");
      foreach ($o->table("core.orgs")->get(["id", "deleted_at"]) as $org) {
        $n = $o->transaction(function () use ($o, $org) {
          $o->select("SELECT set_config(?, ?, true)", ["app.org_id", $org->id]);
          return $o->table("app.member_book_snapshots")->count();
        });
        if ($n > 0) {
          $key = $o->table("core.org_keys")->where("org_id", $org->id)->exists();
          echo $org->id, " fotografie=", $n, " chiave=", $key ? "si" : "NO", " cancellata=", $org->deleted_at === null ? "no" : "SI", PHP_EOL;
        }
      }
      echo "fine", PHP_EOL;
    ' > "$F" 2>&1 || true
    prune_files conta-fotografie
    echo "conta-fotografie: salvato in $F"
    ;;
  cancellazioni)
    # Sola lettura (decisione del titolare, 16/11/2026): com'è andata la cancellazione notturna e che cosa resta delle associazioni
    # sospese, chiuse o cancellate. Nessun nome né slug: l uscita finisce nel log pubblico del workflow, solo identificativi tecnici e conteggi. Nessuna scrittura.
    # L uscita completa (righe del registro, stato per associazione, log) va su file; nel log solo i conteggi.
    cd "$BASE/current"
    F="$(newfile cancellazioni)"
    {
    echo "== Registro dello staff: cancellazioni dal 13/11 =="
    "$PHP" artisan tinker --execute='
      $c = DB::connection("pgsql_owner");
      $n = 0;
      $rows = $c->table("core.platform_audit")->whereIn("action", ["org.purged", "org.purge_failed", "org.purge_stopped"])->where("created_at", ">=", "2026-11-13")->orderBy("created_at")->get(["created_at", "action", "subject", "details"]);
      foreach ($rows as $r) { $n++; echo $r->created_at, " ", $r->action, " ", $r->subject ?? "-", " ", $r->details, PHP_EOL; }
      if ($n === 0) { echo "(nessuna riga: la cancellazione non ha preso ne tentato nessuna associazione)", PHP_EOL; }
      echo "== Avvisi registrati (la cancellazione parte solo dopo l ultimo avviso) ==", PHP_EOL;
      foreach ($c->table("core.org_notices")->get(["kind", "sent_at"])->groupBy("kind") as $k => $g) { echo $k, ": ", $g->count(), PHP_EOL; }
      echo "== Associazioni sospese, chiuse o cancellate ==", PHP_EOL;
      $names = app(App\Modules\Core\Contracts\DatabaseNames::class);
      $orgs = $c->table("core.orgs")->where(fn ($q) => $q->whereIn("status", ["suspended", "closed"])->orWhereNotNull("deleted_at"))->orderBy("id")->get(["id", "status", "suspended_at", "deleted_at", "database"]);
      foreach ($orgs as $o) {
        $ent = $c->table("core.org_entitlements")->where("org_id", $o->id)->first(["status", "until"]);
        $users = $c->transaction(function () use ($c, $o) { $c->select("SELECT set_config(?, ?, true)", ["app.org_id", $o->id]); return $c->table("core.org_users")->where("org_id", $o->id)->count(); });
        $domains = $c->transaction(function () use ($c, $o) { $c->select("SELECT set_config(?, ?, true)", ["app.org_id", $o->id]); return $c->table("core.org_domains")->where("org_id", $o->id)->count(); });
        $keys = $c->transaction(function () use ($c, $o) { $c->select("SELECT set_config(?, ?, true)", ["app.org_id", $o->id]); return $c->table("core.org_keys")->where("org_id", $o->id)->count(); });
        $data = is_string($o->database) && $o->database !== "" ? DB::connection($names->ownerConnection($o->database)) : $c;
        $rowsLeft = $data->transaction(function () use ($data, $o) {
          $data->select("SELECT set_config(?, ?, true)", ["app.org_id", $o->id]);
          $tot = 0;
          $tables = $data->select("SELECT c.table_schema || ? || c.table_name AS t FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name WHERE c.column_name = ? AND t.table_type = ? AND c.table_schema IN (?, ?, ?, ?) ORDER BY 1", [".", "org_id", "BASE TABLE", "app", "sites", "portal", "audit"]);
          foreach ($tables as $t) { if (preg_match("/^(app|sites|portal|audit)\.[a-z][a-z0-9_]*$/", $t->t) === 1) { $tot += (int) $data->scalar("SELECT count(*) FROM ".$t->t." WHERE org_id = ?", [$o->id]); } }
          return $tot;
        });
        echo $o->id, " stato=", $o->status, " sospesa=", $o->suspended_at ?? "-", " cancellata=", $o->deleted_at ?? "no", " diritti=", $ent->status ?? "-", " until=", $ent->until ?? "-", " righe=", $rowsLeft, " utenti=", $users, " domini=", $domains, " chiavi=", $keys, " cartella=", Storage::disk("org_files")->exists($o->id) ? "si" : "no", PHP_EOL;
      }
      echo "fine (", $orgs->count(), " associazioni)", PHP_EOL;
    ' || true
    echo "== Log: righe sulla cancellazione dal 14/11 =="
    grep -hiE "purge|cancellat" "$BASE/shared/storage/logs/"*.log 2>/dev/null | grep -E "^\[2026-11-(1[4-9]|2[0-9])" | tail -40 | cut -c1-300 || true
    } > "$F" 2>&1 || true
    prune_files cancellazioni
    echo "cancellazioni: salvato in $F"
    ;;
  permessi-backup)
    # Sola lettura: privilegi del ruolo dei backup fuori da SELECT. Atteso: nessuna riga.
    # Ruolo ed elenco dei privilegi vanno su file; nel log solo il conteggio.
    cd "$BASE/current"
    F="$(newfile permessi-backup)"
    "$PHP" artisan tinker --execute='
      $role = DB::connection("pgsql_owner")->getConfig("backup_role");
      $rows = DB::connection("pgsql_owner")->select("SELECT table_schema, table_name, privilege_type FROM information_schema.role_table_grants WHERE grantee = ? AND privilege_type <> ? ORDER BY 1, 2, 3", [$role, "SELECT"]);
      echo "Ruolo dei backup: ", $role, PHP_EOL, "Privilegi oltre SELECT: ", count($rows), PHP_EOL;
      foreach ($rows as $r) { echo $r->table_schema, ".", $r->table_name, " ", $r->privilege_type, PHP_EOL; }
    ' > "$F" 2>&1 || true
    prune_files permessi-backup
    echo "permessi-backup: salvato in $F"
    ;;
  verifica-registro)
    # Sola lettura: verifica la catena del registro delle azioni di tutte le associazioni e stampa l'esito (nessun dato personale).
    # L'uscita (che può nominare associazioni e partizioni) va su file; nel log solo l'esito.
    cd "$BASE/current"
    F="$(newfile verifica-registro)"; rc=0
    "$PHP" artisan saas:audit:verify --full > "$F" 2>&1 || rc=$?
    prune_files verifica-registro
    [ "$rc" -eq 0 ] && echo "Verifica del registro: conclusa senza errori." || echo "Verifica del registro: conclusa con errori."
    echo "verifica-registro: salvato in $F"
    ;;
  indici-registro)
    # Sola lettura, con il ruolo dei backup: letture di ogni indice del registro delle azioni, sommate sulle partizioni,
    # per ogni database, con la data dell'ultimo azzeramento delle statistiche (H28: conferma che log_org_subject non
    # lo legge nessuno prima di toglierlo). I nomi dei database vanno su file; nel log solo l'esito.
    cd "$BASE/current"
    F="$(newfile indici-registro)"; rc=0
    "$PHP" artisan saas:audit:index-usage > "$F" 2>&1 || rc=$?
    prune_files indici-registro
    [ "$rc" -eq 0 ] && echo "Indici del registro: letti su tutti i database." || echo "Indici del registro: ERRORE su qualche database."
    echo "Letture per indice: uscita salvata in $F"
    exit "$rc"
    ;;
  formato-dry-run)
    # Sola lettura: prova del passaggio dei campi cifrati al formato legato alla riga (0x02). Non scrive nulla e stampa
    # solo conteggi per associazione e tabella; esce con errore se qualche campo non si decifra. Il passaggio vero
    # (saas:crypt:upgrade-format senza --dry-run) NON è tra queste azioni.
    cd "$BASE/current"
    F="$(newfile formato-dry-run)"; rc=0
    "$PHP" artisan saas:crypt:upgrade-format --dry-run > "$F" 2>&1 || rc=$?
    prune_files formato-dry-run
    [ "$rc" -eq 0 ] && echo "Prova del formato: ok (nessun campo non decifrabile)." || echo "Prova del formato: ERRORE (qualche campo non si decifra)."
    echo "Conteggi per associazione e tabella: uscita salvata in $F"
    exit "$rc"
    ;;
  coda)
    # Sola lettura: stato della coda dei lavori, senza dati personali (solo numeri). Se il lavoratore (cron ogni minuto)
    # è fermo, i lavori restano in attesa e il più vecchio invecchia.
    # Numeri su file in shared/ (600); nel log solo «salvato in».
    cd "$BASE/current"
    F="$(newfile coda)"
    "$PHP" artisan tinker --execute='
      $db = DB::connection("pgsql");
      $pending = $db->table("core.jobs")->whereNull("reserved_at")->count();
      $reserved = $db->table("core.jobs")->whereNotNull("reserved_at")->count();
      $oldest = $db->table("core.jobs")->whereNull("reserved_at")->min("available_at");
      $failed = $db->table("core.failed_jobs")->count();
      $failed24 = $db->table("core.failed_jobs")->where("failed_at", ">", now()->subDay())->count();
      echo "In attesa: ", $pending, PHP_EOL, "In lavorazione: ", $reserved, PHP_EOL;
      echo "Il più vecchio in attesa da (minuti): ", is_numeric($oldest) ? max(0, intdiv(time() - (int) $oldest, 60)) : "nessuno", PHP_EOL;
      echo "Falliti in tutto: ", $failed, PHP_EOL, "Falliti nelle ultime 24 ore: ", $failed24, PHP_EOL;
    ' > "$F" 2>&1 || true
    prune_files coda
    echo "coda: salvato in $F"
    ;;
  variabili)
    # Sola lettura: lo STATO reale del server va su file in shared/ (600), nel log pubblico solo «salvato in». Dentro il file:
    # 1) lo stato di ogni variabile del .env (mai il valore, salvo interruttori e scelte non segrete; i commenti in riga non contano);
    # 2) la scelta EFFETTIVA letta dalla configurazione caricata dall'applicazione (nome della scelta; per host, utenti,
    #    chiavi e impronte solo impostata/vuota).
    F="$(newfile variabili)"
    {
      echo "== Variabili del .env (stato) =="
      for v in APP_DEBUG SAAS_HEALTH_STRICT SAAS_REQUIRE_TWO_FACTOR SAAS_PURGE_ENABLED SAAS_NOTICES_ENABLED SAAS_AUDIT_PRUNE_ENABLED SAAS_UNIFIED_LOGIN SAAS_UNIFIED_OPERATORS SAAS_STAFF_SSO SAAS_STAFF_ISSUER SAAS_DEMO SESSION_SECURE_COOKIE; do
        var_state bool "$v" "$(get "$v")"
      done
      for v in APP_ENV DB_SSLMODE SAAS_KEY_VAULT MAIL_MAILER SAAS_MAIL_PRIMARY CACHE_STORE QUEUE_CONNECTION SESSION_DRIVER DB_CONNECTION SAAS_BACKUP_DRIVER REDIS_CLIENT; do
        var_state scelta "$v" "$(get "$v")"
      done
      for v in MAIL_HOST MAIL_USERNAME MAIL_PASSWORD EMAILIT_HOST EMAILIT_USERNAME EMAILIT_PASSWORD EMAILIT_PORT SESSION_COOKIE DB_RESTORE_DATABASE SAAS_BACKUP_PUBLIC_KEY SAAS_BACKUP_SECRET_KEY SAAS_BACKUP_SFTP_HOST SAAS_BACKUP_SFTP_USERNAME SAAS_BACKUP_SFTP_FINGERPRINT SAAS_BACKUP_SFTP_PORT SAAS_BACKUP_SFTP_ROOT SAAS_BACKUP_SFTP_KEY_PATH REDIS_HOST REDIS_PORT REDIS_PASSWORD REDIS_URL REDIS_DB REDIS_CACHE_DB SAAS_KEY_SERVICE_URL SAAS_KEY_SERVICE_SIGNING_KEY SAAS_MASTER_KEY SAAS_PG_DUMP SAAS_PG_RESTORE; do
        var_state segreta "$v" "$(get "$v")"
      done
      if "$PHP" -r 'exit(extension_loaded("apcu") ? 0 : 1);' 2>/dev/null; then echo "APCu (php da riga di comando) = estensione caricata"; else echo "APCu (php da riga di comando) = estensione NON caricata"; fi
      pgd="$(get SAAS_PG_DUMP)"
      if [[ "$pgd" =~ ^/[A-Za-z0-9_./-]+$ ]] && [ -x "$pgd" ]; then
        echo "pg_dump configurato = versione $("$pgd" --version 2>/dev/null | head -1 | grep -oE '[0-9]+(\.[0-9]+)*' | head -1)"
      else echo "pg_dump configurato = non eseguibile o non impostato"; fi
      echo "DB_HOST = $(db_host_class "$(get DB_HOST)")"
      echo
      echo "== Scelta effettiva (configurazione caricata dall'applicazione) =="
      ( cd "$BASE/current" && "$PHP" artisan tinker --execute='
        $pick = fn ($v, array $ok): string => is_string($v) && in_array($v, $ok, true) ? $v : (trim((string) $v) === "" ? "vuota" : "impostata (nome non in elenco)");
        $set = fn ($v): string => trim((string) $v) !== "" ? "impostata" : "vuota";
        $flag = fn ($v): string => $v ? "acceso" : "spento";
        $line = function (string $label, string $value): void { echo $label, " = ", $value, PHP_EOL; };
        $line("app.env", $pick(config("app.env"), ["local", "production", "staging", "testing"]));
        $line("app.debug", $flag(config("app.debug")));
        $line("saas.crypto.vault", $pick(config("saas.crypto.vault"), ["local", "remote"]));
        $line("saas.crypto.master_key", $set(config("saas.crypto.master_key")));
        $line("saas.crypto.master_key_old", $set(config("saas.crypto.master_key_old")));
        $line("saas.crypto.service_url", $set(config("saas.crypto.service_url")));
        $line("saas.crypto.signing_key", $set(config("saas.crypto.signing_key")));
        $line("saas.auth.require_two_factor", $flag(config("saas.auth.require_two_factor")));
        $line("mail.default", $pick(config("mail.default"), ["smtp", "log", "array", "emailit", "failover", "sendmail"]));
        $line("saas.mail_queue.primary", $pick(config("saas.mail_queue.primary"), ["cpanel", "emailit"]));
        $line("mail.mailers.smtp.host", $set(config("mail.mailers.smtp.host")));
        $line("mail.mailers.smtp.username", $set(config("mail.mailers.smtp.username")));
        $line("mail.mailers.smtp.password", $set(config("mail.mailers.smtp.password")));
        $line("mail.mailers.emailit.password", $set(config("mail.mailers.emailit.password")));
        $line("cache.default", $pick(config("cache.default"), ["database", "file", "array", "redis", "apc", "apcu"]));
        $line("queue.default", $pick(config("queue.default"), ["database", "sync", "redis"]));
        $line("session.driver", $pick(config("session.driver"), ["database", "file", "array", "redis", "cookie"]));
        $line("database.default", $pick(config("database.default"), ["pgsql"]));
        $h = (string) config("database.connections.pgsql.host");
        $line("database.connections.pgsql.host", $h === "" ? "vuoto" : (in_array($h, ["localhost", "127.0.0.1", "::1"], true) ? $h : (str_starts_with($h, "/") ? "socket" : "altro")));
        $line("database.connections.pgsql.sslmode", $pick(config("database.connections.pgsql.sslmode"), ["disable", "allow", "prefer", "require", "verify-ca", "verify-full"]));
        $line("saas.backup.public_key", $set(config("saas.backup.public_key")));
        $line("saas.backup.secret_key", $set(config("saas.backup.secret_key")));
        $line("filesystems.disks.backups.driver", $pick(config("filesystems.disks.backups.driver"), ["local", "sftp"]));
        $line("filesystems.disks.backups.host", $set(config("filesystems.disks.backups.host")));
        $line("filesystems.disks.backups.username", $set(config("filesystems.disks.backups.username")));
        $line("filesystems.disks.backups.hostFingerprint", $set(config("filesystems.disks.backups.hostFingerprint")));
        $line("filesystems.disks.backups.privateKey", $set(config("filesystems.disks.backups.privateKey")));
        $line("saas.portal.purge_enabled", $flag(config("saas.portal.purge_enabled")));
        $line("saas.portal.notices_enabled", $flag(config("saas.portal.notices_enabled")));
        $line("saas.audit_prune_enabled", $flag(config("saas.audit_prune_enabled")));
        $line("saas.unified_login.enabled", $flag(config("saas.unified_login.enabled")));
        $line("saas.unified_login.operators", $flag(config("saas.unified_login.operators")));
        $line("saas.staff_sso.enabled", $flag(config("saas.staff_sso.enabled")));
        $line("saas.staff_issuer.enabled", $flag(config("saas.staff_issuer.enabled")));
        $line("saas.demo.enabled", $flag(config("saas.demo.enabled")));
        $line("saas.proxy_secret", $set(config("saas.proxy_secret")));
        $line("saas.trusted_proxies", $set(config("saas.trusted_proxies")));
      ' 2>&1 ) || echo "non disponibile: la configurazione dell'applicazione non si è letta"
    } > "$F" 2>&1 || true
    prune_files variabili
    echo "variabili: salvato in $F"
    ;;
  interruttori)
    # Sola lettura: interruttori e scelte non segrete del .env. Tutto su file in shared/ (600), nel log solo «salvato in».
    F="$(newfile interruttori)"
    {
      for v in SAAS_UNIFIED_OPERATORS SAAS_UNIFIED_LOGIN SAAS_REQUIRE_TWO_FACTOR SAAS_STAFF_SSO SAAS_STAFF_ISSUER SAAS_NOTICES_ENABLED SAAS_PURGE_ENABLED SAAS_KEY_VAULT SAAS_DEMO; do
        val="$(get "$v")"
        if [ -z "$val" ]; then echo "$v = (non impostato: vale il predefinito)"
        elif [[ "$val" =~ ^(0|1|true|false|on|off|yes|no|local|remote)$ ]]; then echo "$v = $val"
        else echo "$v = impostato"; fi
      done
    } > "$F" 2>&1 || true
    prune_files interruttori
    echo "interruttori: salvato in $F"
    ;;
  sblocca-utente)
    # Sblocco dal supporto (decisione scritta del titolare, 16/11/2026): toglie la verifica in due passaggi a chi lavora
    # nel gestionale e ha finito le richieste per email; azzera i conteggi, annota l'evento e avvisa la persona. L'email è il terzo argomento.
    EMAIL="${3:-}"
    [[ "$EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || { echo "Email non valida." >&2; exit 1; }
    cd "$BASE/current"
    F="$(newfile sblocca-utente)"; rc=0
    "$PHP" artisan saas:user:reset-2fa "$EMAIL" > "$F" 2>&1 || rc=$?
    prune_files sblocca-utente
    [ "$rc" -eq 0 ] && echo "Sblocco eseguito." || echo "Sblocco FALLITO."
    echo "Uscita completa salvata in $F"
    exit "$rc"
    ;;
  spegni-avvisi)
    # Spegne gli avvisi email del gestionale (restano solo le email del portale) e dice se ne sono già partiti.
    set_var SAAS_NOTICES_ENABLED 0
    refresh
    cd "$BASE/current"
    F="$(newfile spegni-avvisi)"
    {
      echo "SAAS_NOTICES_ENABLED: $(onoff "$(get SAAS_NOTICES_ENABLED)")"
      "$PHP" artisan tinker --execute='
        $n = DB::connection("pgsql_owner")->table("core.org_notices")->get(["kind", "sent_at"]);
        echo "Avvisi registrati: ", $n->count(), PHP_EOL;
        foreach ($n->groupBy("kind") as $k => $rows) { echo $k, ": ", $rows->count(), PHP_EOL; }
      ' || true
    } > "$F" 2>&1 || true
    prune_files spegni-avvisi
    echo "Avvisi email: spenti."
    echo "spegni-avvisi: salvato in $F"
    ;;
  percorso-pgdump)
    [[ "$ARG" =~ ^/[A-Za-z0-9_./-]+$ ]] || { echo "Cartella non valida." >&2; exit 1; }
    [ -x "$ARG/pg_dump" ] && [ -x "$ARG/pg_restore" ] || { echo "Nella cartella indicata mancano pg_dump o pg_restore." >&2; exit 1; }
    "$ARG/pg_dump" --version | grep -qE ' 16\.' || { echo "pg_dump nella cartella indicata non è la versione 16." >&2; exit 1; }
    set_var SAAS_PG_DUMP "$ARG/pg_dump"; set_var SAAS_PG_RESTORE "$ARG/pg_restore"
    echo "Impostati SAAS_PG_DUMP e SAAS_PG_RESTORE (versione 16)."
    refresh
    ;;
  imposta-segreto-proxy)
    # Segreto condiviso con il portale (D9): il portale scrive il valore in shared/proxy-secret.txt (600) via SSH; qui lo si valida,
    # lo si mette in SAAS_PROXY_SECRET, si cancella il file. Si stampa solo l'esito e la lunghezza, mai il valore.
    SECRET_FILE="$BASE/shared/proxy-secret.txt"
    [ -f "$SECRET_FILE" ] || { echo "Manca $SECRET_FILE: il portale deve scriverlo prima (permessi 600)." >&2; exit 1; }
    value="$(tr -d '\r\n' < "$SECRET_FILE")"
    [[ "$value" =~ ^[A-Za-z0-9+/=_-]{32,200}$ ]] || { rm -f "$SECRET_FILE"; echo "Segreto non valido (32-200 caratteri alfanumerici, + / = _ -). File cancellato." >&2; exit 1; }
    set_var SAAS_PROXY_SECRET "$value"
    rm -f "$SECRET_FILE"
    refresh
    F="$(newfile segreto-proxy)"
    {
      echo "SAAS_PROXY_SECRET impostata (${#value} caratteri)."
      echo "SAAS_TRUSTED_PROXIES: $([ -n "$(get SAAS_TRUSTED_PROXIES)" ] && echo impostata || echo vuota) (con il segreto non si usa più: si può svuotare dopo la prova)"
    } > "$F"
    prune_files segreto-proxy
    echo "SAAS_PROXY_SECRET impostata. File temporaneo cancellato."
    echo "imposta-segreto-proxy: salvato in $F"
    ;;
  pulizia-log|pulizia-log-esegui)
    # Log del server oltre 90 giorni (titolare 10/12/2026, deploy/log-cleanup.sh). «pulizia-log» = prova, nessuna modifica;
    # «pulizia-log-esegui» accende la pulizia notturna e la fa subito. Elenco dei file su file 600, nel log solo i numeri.
    F="$(newfile pulizia-log)"
    if [ "$ACTION" = pulizia-log-esegui ]; then ( umask 077; : > "$BASE/shared/.pulizia-log-accesa" ); M=apply; else M=list; fi
    BASE="$BASE" bash "$BASE/current/deploy/log-cleanup.sh" "$M" > "$F" 2>&1
    prune_files pulizia-log
    echo "pulizia-log: salvato in $F"; grep "^RIEPILOGO" "$F"
    ;;
  copie-env)
    # Sola lettura: nessuna cancellazione. Mostra cosa farebbe la rotazione (solo nomi, niente contenuti).
    echo "Rotazione automatica: $([ -f "$ROTATION_FLAG" ] && echo accesa || echo "spenta (non cancella nulla da sola)")"
    echo "Cancellerebbe (massimo $ENV_BAK_KEEP copie, nessuna oltre $ENV_BAK_DAYS giorni):"
    env_bak_prune list | sed -e 's#.*/#  #'
    ;;
  pulisci-copie-env)
    # Applica la rotazione una volta e accende quella automatica. Da lanciare solo dopo il via del titolare.
    n="$(env_bak_prune delete | wc -l)"
    ( umask 077; : > "$ROTATION_FLAG" )
    echo "Copie cancellate: $n. Rotazione automatica accesa (massimo $ENV_BAK_KEEP copie, nessuna oltre $ENV_BAK_DAYS giorni)."
    ;;
  permessi-db)
    # Riduce i permessi del ruolo applicativo. Prima salva i permessi attuali in shared/grants-backup-<data>.sql
    # (ripristino: azione ripristina-permessi); poi toglie CREATE sugli schemi, TRUNCATE/REFERENCES/TRIGGER sulle tabelle e la lettura di public.migrations.
    cd "$BASE/current"
    F="$(newfile permessi-db)"
    GRANTS_BACKUP="$BASE/shared/grants-backup-$(date -u +%Y%m%d%H%M%S).sql" "$PHP" artisan tinker --execute='
      $db = DB::connection("pgsql_owner");
      $role = DB::connection("pgsql")->selectOne("select current_user as u")->u;
      $r = "\"".str_replace("\"", "\"\"", $role)."\"";
      $lines = [];
      foreach (["public", "app", "audit", "sites", "core"] as $schema) {
        if ($db->selectOne("select has_schema_privilege(?, ?, ?) as h", [$role, $schema, "CREATE"])->h) { $lines[] = "GRANT CREATE ON SCHEMA {$schema} TO {$r}"; }
      }
      $rows = $db->select("select table_schema, table_name, privilege_type from information_schema.role_table_grants where grantee = ? and privilege_type in (?, ?, ?, ?)", [$role, "TRUNCATE", "REFERENCES", "TRIGGER", "SELECT"]);
      foreach ($rows as $row) {
        if ($row->privilege_type === "SELECT" && !($row->table_schema === "public" && $row->table_name === "migrations")) { continue; }
        $lines[] = "GRANT {$row->privilege_type} ON {$row->table_schema}.{$row->table_name} TO {$r}";
      }
      $file = getenv("GRANTS_BACKUP");
      file_put_contents($file, implode(";\n", $lines).(count($lines) ? ";\n" : ""));
      chmod($file, 0600);
      echo "Permessi attuali salvati in shared/ (", count($lines), " righe)", PHP_EOL;
      foreach (["public", "app", "audit", "sites", "core"] as $schema) { $db->statement("REVOKE CREATE ON SCHEMA {$schema} FROM {$r}"); }
      foreach (["app", "audit", "sites", "core"] as $schema) { $db->statement("REVOKE TRUNCATE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA {$schema} FROM {$r}"); }
      if ($db->selectOne("select to_regclass(?) as t", ["public.migrations"])->t !== null) { $db->statement("REVOKE ALL ON public.migrations FROM {$r}"); }
      echo "Permessi ridotti per il ruolo applicativo", PHP_EOL;
      // I poteri in più arrivano dal ruolo di cui il ruolo applicativo fa parte (eredita CREATE, TRUNCATE, ecc.):
      // NOINHERIT li toglie senza toccare i permessi diretti. Se la applicazione non legge più le sue tabelle, si torna indietro da soli.
      file_put_contents($file, "ALTER ROLE {$r} INHERIT;\n", FILE_APPEND);
      $db->statement("ALTER ROLE {$r} NOINHERIT");
      try {
        $app = DB::connection("pgsql");
        $app->purge();
        foreach (["app.orgs", "core.users", "core.sessions"] as $table) { $app->selectOne("select 1 from {$table} limit 1"); }
        echo "NOINHERIT applicato, l\u{0027}applicazione legge ancora le sue tabelle", PHP_EOL;
      } catch (Throwable $e) {
        $db->statement("ALTER ROLE {$r} INHERIT");
        echo "NOINHERIT annullato: l applicazione non leggeva piu le sue tabelle", PHP_EOL;
      }
    ' >> "$F" 2>&1
    "$PHP" artisan saas:health --skip-migrations 2>&1 | grep -E "permessi|ruolo|ruoli|ERRORE|AVVISO" >> "$F" || true
    prune_files permessi-db
    echo "permessi-db: salvato in $F"
    ;;
  svuota-proxy-fidati)
    # Solo con SAAS_PROXY_SECRET impostata: l'elenco dei proxy fidati non serve più (conta il segreto condiviso).
    [ -n "$(get SAAS_PROXY_SECRET)" ] || { echo "SAAS_PROXY_SECRET è vuota: non svuoto l'elenco." >&2; exit 1; }
    set_var SAAS_TRUSTED_PROXIES ""
    refresh
    F="$(newfile svuota-proxy-fidati)"
    echo "SAAS_TRUSTED_PROXIES: $([ -n "$(get SAAS_TRUSTED_PROXIES)" ] && echo impostata || echo vuota)" > "$F"
    prune_files svuota-proxy-fidati
    echo "svuota-proxy-fidati: eseguita."
    echo "svuota-proxy-fidati: salvato in $F"
    ;;
  prova-recupero)
    # Prova che sull'hosting Argon2id con i parametri della copia di recupero funziona (memoria, tempo): cifra e riapre in memoria
    # un contenuto di prova con una frase di prova. Non scrive file, non tocca chiavi vere, non stampa segreti.
    cd "$BASE/current"
    F="$(newfile prova-recupero)"
    "$PHP" artisan tinker --execute='
      $t = microtime(true);
      $frase = "frase di prova soltanto per questa verifica";
      $sealed = App\Modules\Cifratura\Keys\RecoveryFile::seal(["service_url" => "https://prova.invalid"], $frase);
      $open = App\Modules\Cifratura\Keys\RecoveryFile::open($sealed, $frase);
      $ok = ($open["items"]["service_url"] ?? null) === "https://prova.invalid";
      echo "Cifratura e riapertura di prova: ", $ok ? "riuscite" : "FALLITE", " in ", round(microtime(true) - $t, 2), " s", PHP_EOL;
      echo "memoria: memory_limit PHP = ", ini_get("memory_limit"), "; picco ", round(memory_get_peak_usage(true) / 1048576), " MiB", PHP_EOL;
      try { App\Modules\Cifratura\Keys\RecoveryFile::open($sealed, "altra frase sbagliata di prova"); echo "ERRORE: frase sbagliata accettata", PHP_EOL; } catch (Throwable $e) { echo "Frase sbagliata rifiutata come previsto", PHP_EOL; }
    ' > "$F" 2>&1 || true
    prune_files prova-recupero
    grep -v '^memoria:' "$F" || true
    echo "Dettaglio (memoria): uscita salvata in $F"
    mkdir -p "$HOME/recupero" && chmod 700 "$HOME/recupero" && echo "Cartella recupero pronta nella home (permessi 700, fuori dalla cartella web)."
    ;;
  prova-ip)
    # NON è nel workflow pubblico (l'indirizzo IP resterebbe visibile nel run): si lancia solo via SSH, `bash -s -- prova-ip <indirizzo> < ops.sh`.
    # Sola lettura: quante richieste ha contato il limite dell'API dello staff per l'indirizzo dato (secondo argomento).
    # Serve a provare che dietro il proxy del portale il SaaS vede l'indirizzo vero del visitatore e non quello del server.
    [[ "$ARG" =~ ^[0-9a-fA-F:.]{3,45}$ ]] || { echo "Indirizzo IP non valido." >&2; exit 1; }
    cd "$BASE/current"
    PROVA_IP="$ARG" "$PHP" artisan tinker --execute='
      $ip = getenv("PROVA_IP");
      $k = "staff-api|".$ip;
      echo "richieste contate per l indirizzo indicato = ", max(Illuminate\Support\Facades\RateLimiter::attempts(md5("staff-api".$k)), Illuminate\Support\Facades\RateLimiter::attempts("staff-api".$k)), PHP_EOL;
    '
    ;;
  permessi-diagnosi)
    # Sola lettura: da dove arrivano i permessi (ACL di uno schema e di una tabella, ruoli di cui fa parte il ruolo applicativo).
    # Tutta l uscita va su file (ruoli, ACL): nel log solo il percorso.
    cd "$BASE/current"
    F="$(newfile permessi-diagnosi)"
    "$PHP" artisan tinker --execute='
      $db = DB::connection("pgsql_owner");
      $role = DB::connection("pgsql")->selectOne("select current_user as u")->u;
      echo "ruolo: ", $role, PHP_EOL;
      foreach ($db->select("select p.rolname from pg_auth_members m join pg_roles r on r.oid = m.member join pg_roles p on p.oid = m.roleid where r.rolname = ?", [$role]) as $x) { echo "membro di: ", $x->rolname, PHP_EOL; }
      foreach ($db->select("select nspname, nspacl::text as acl from pg_namespace where nspname in (?, ?, ?, ?, ?)", ["public", "app", "audit", "sites", "core"]) as $x) { echo "schema ", $x->nspname, ": ", $x->acl, PHP_EOL; }
      foreach ($db->select("select n.nspname || ? || c.relname as t, c.relacl::text as acl from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = ? and c.relkind = ? limit 2", [".", "app", "r"]) as $x) { echo $x->t, ": ", $x->acl, PHP_EOL; }
      foreach ($db->select("select pg_get_userbyid(defaclrole) as chi, defaclnamespace::regnamespace::text as schema, defaclobjtype as tipo, defaclacl::text as acl from pg_default_acl") as $x) { echo "default: ", $x->chi, " ", $x->schema, " ", $x->tipo, " ", $x->acl, PHP_EOL; }
    ' > "$F" 2>&1 || true
    prune_files permessi-diagnosi
    echo "permessi-diagnosi salvata in $F"
    ;;
  db-proprieta)
    # Sola lettura (solo SELECT sul catalogo, col ruolo proprietario pgsql_owner): inventario del database di produzione.
    # Proprietari del database e di schemi, tabelle, viste, sequenze, funzioni (conteggi e poi elenco); ruoli di gruppo dei
    # ruoli app/backup/owner (con admin/inherit/set se la versione lo permette); privilegi dei ruoli di gruppo e dei tre ruoli
    # su schemi e tabelle con chi li ha concessi; default privileges; CREATE sul database; RLS e FORCE RLS per tabella;
    # se app è NOINHERIT. Gira in una transazione READ ONLY con statement_timeout di 20 s (sola lettura anche per il database), chiusa con ROLLBACK. Tutto su file in shared/ (600): nel log solo «salvato in».
    cd "$BASE/current"
    F="$(newfile db-proprieta)"
    "$PHP" artisan tinker --execute='
      $db = DB::connection("pgsql_owner");
      $roles = ["app" => (string) config("database.connections.pgsql.username"), "backup" => (string) config("database.connections.pgsql_owner.backup_role"), "owner" => (string) config("database.connections.pgsql_owner.username")];
      $db->beginTransaction();
      $db->statement("SET TRANSACTION READ ONLY");
      $db->statement("SET LOCAL statement_timeout = \u{0027}20s\u{0027}");
      $sec = function (string $title, Closure $f) use ($db): void {
        echo PHP_EOL, "== ", $title, " ==", PHP_EOL;
        try { $db->statement("SAVEPOINT sezione"); $f(); $db->statement("RELEASE SAVEPOINT sezione"); }
        catch (Throwable $e) { echo "non disponibile (", get_class($e), ")", PHP_EOL; try { $db->statement("ROLLBACK TO SAVEPOINT sezione"); } catch (Throwable $e2) {} }
      };
      $user ="n.nspname !~ ? and n.nspname <> ?";
      $uargs = ["^pg_", "information_schema"];

      $sec("Proprietario del database", function () use ($db) {
        $r = $db->selectOne("select pg_get_userbyid(datdba) as o from pg_database where datname = current_database()");
        echo "proprietario: ", $r->o, PHP_EOL;
      });

      $objects = [];
      $sec("Proprietari degli oggetti (raggruppati)", function () use ($db, $user, $uargs, &$objects) {
        foreach ($db->select("select ? as k, n.nspname as nome, pg_get_userbyid(n.nspowner) as o from pg_namespace n where {$user}", array_merge(["schema"], $uargs)) as $r) { $objects[] = [$r->k, $r->nome, $r->o]; }
        $kinds = ["r" => "tabella", "p" => "tabella partizionata", "v" => "vista", "m" => "vista materializzata", "S" => "sequenza", "f" => "tabella esterna"];
        foreach ($db->select("select c.relkind as k, n.nspname || ? || c.relname as nome, pg_get_userbyid(c.relowner) as o from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind in (?, ?, ?, ?, ?, ?) and {$user}", array_merge([".", "r", "p", "v", "m", "S", "f"], $uargs)) as $r) { $objects[] = [$kinds[$r->k] ?? $r->k, $r->nome, $r->o]; }
        foreach ($db->select("select n.nspname || ? || p.proname as nome, pg_get_userbyid(p.proowner) as o from pg_proc p join pg_namespace n on n.oid = p.pronamespace where {$user}", array_merge(["."], $uargs)) as $r) { $objects[] = ["funzione", $r->nome, $r->o]; }
        $count = [];
        foreach ($objects as [$k, $n, $o]) { $count[$o][$k] = ($count[$o][$k] ?? 0) + 1; }
        ksort($count);
        foreach ($count as $o => $byKind) { ksort($byKind); echo $o, ": "; foreach ($byKind as $k => $c) { echo $k, "=", $c, " "; } echo PHP_EOL; }
      });
      $sec("Proprietari degli oggetti (elenco)", function () use (&$objects) {
        usort($objects, fn ($a, $b) => [$a[2], $a[0], $a[1]] <=> [$b[2], $b[0], $b[1]]);
        foreach ($objects as [$k, $n, $o]) { echo $o, " ", $k, " ", $n, PHP_EOL; }
      });

      $sec("Ruoli: attributi e ruoli di gruppo", function () use ($db, $roles) {
        $v16 = (int) $db->selectOne("select count(*) as n from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?", ["pg_catalog", "pg_auth_members", "inherit_option"])->n > 0;
        echo "versione del server con inherit/set per appartenenza: ", $v16 ? "si" : "no", PHP_EOL;
        foreach ($roles as $label => $name) {
          $r = $db->selectOne("select rolinherit, rolsuper, rolcreaterole, rolcreatedb, rolbypassrls, rolcanlogin from pg_roles where rolname = ?", [$name]);
          if ($r === null) { echo $label, ": ruolo non trovato", PHP_EOL; continue; }
          echo $label, ": noinherit=", $r->rolinherit ? "NO (inherit)" : "SI", " superuser=", var_export($r->rolsuper, true), " createrole=", var_export($r->rolcreaterole, true), " createdb=", var_export($r->rolcreatedb, true), " bypassrls=", var_export($r->rolbypassrls, true), " login=", var_export($r->rolcanlogin, true), PHP_EOL;
          $cols = $v16 ? "m.admin_option, m.inherit_option, m.set_option" : "m.admin_option";
          foreach ($db->select("select p.rolname as grp, {$cols} from pg_auth_members m join pg_roles r on r.oid = m.member join pg_roles p on p.oid = m.roleid where r.rolname = ? order by 1", [$name]) as $g) {
            echo "  membro di ", $g->grp, " admin=", var_export($g->admin_option, true), $v16 ? " inherit=".var_export($g->inherit_option, true)." set=".var_export($g->set_option, true) : "", PHP_EOL;
          }
        }
      });

      $names = array_values(array_filter($roles));
      $groups = [];
      $sec("Ruoli di gruppo (raccolti)", function () use ($db, $names, &$groups) {
        foreach ($names as $n) {
          foreach ($db->select("select p.rolname as grp from pg_auth_members m join pg_roles r on r.oid = m.member join pg_roles p on p.oid = m.roleid where r.rolname = ?", [$n]) as $g) { $groups[$g->grp] = true; }
        }
        echo count($groups), " ruoli di gruppo", PHP_EOL;
      });
      $who = function () use ($names, &$groups): array { return array_values(array_unique(array_merge($names, array_keys($groups)))); };

      $sec("Privilegi su schemi (ruoli di gruppo e ruoli app/backup/owner; chi li ha concessi)", function () use ($db, $who) {
        $w = $who(); if ($w === []) { echo "(nessun ruolo)", PHP_EOL; return; }
        $in = implode(",", array_fill(0, count($w), "?"));
        foreach ($db->select("select n.nspname as s, pg_get_userbyid(a.grantee) as chi, a.privilege_type as p, pg_get_userbyid(a.grantor) as grantor, a.is_grantable as g from pg_namespace n, aclexplode(n.nspacl) a where a.grantee <> 0 and pg_get_userbyid(a.grantee) in ({$in}) order by 1, 2, 3", $w) as $r) {
          echo $r->s, " ", $r->chi, " ", $r->p, " concesso da ", $r->grantor, $r->g ? " (con grant option)" : "", PHP_EOL;
        }
      });
      $sec("Privilegi su tabelle (raggruppati per ruolo, privilegio e chi li ha concessi)", function () use ($db, $who) {
        $w = $who(); if ($w === []) { echo "(nessun ruolo)", PHP_EOL; return; }
        $in = implode(",", array_fill(0, count($w), "?"));
        foreach ($db->select("select pg_get_userbyid(a.grantee) as chi, a.privilege_type as p, pg_get_userbyid(a.grantor) as grantor, count(*) as n from pg_class c join pg_namespace n on n.oid = c.relnamespace, aclexplode(c.relacl) a where c.relkind in (?, ?, ?, ?) and a.grantee <> 0 and pg_get_userbyid(a.grantee) in ({$in}) group by 1, 2, 3 order by 1, 2, 3", array_merge(["r", "p", "v", "m"], $w)) as $r) {
          echo $r->chi, " ", $r->p, " concesso da ", $r->grantor, ": ", $r->n, " tabelle", PHP_EOL;
        }
      });
      $sec("Privilegi su tabelle (elenco)", function () use ($db, $who) {
        $w = $who(); if ($w === []) { echo "(nessun ruolo)", PHP_EOL; return; }
        $in = implode(",", array_fill(0, count($w), "?"));
        foreach ($db->select("select n.nspname || ? || c.relname as t, pg_get_userbyid(a.grantee) as chi, a.privilege_type as p, pg_get_userbyid(a.grantor) as grantor from pg_class c join pg_namespace n on n.oid = c.relnamespace, aclexplode(c.relacl) a where c.relkind in (?, ?, ?, ?) and a.grantee <> 0 and pg_get_userbyid(a.grantee) in ({$in}) order by 1, 2, 3", array_merge([".", "r", "p", "v", "m"], $w)) as $r) {
          echo $r->t, " ", $r->chi, " ", $r->p, " concesso da ", $r->grantor, PHP_EOL;
        }
      });

      $sec("Privilegi predefiniti (pg_default_acl)", function () use ($db) {
        foreach ($db->select("select pg_get_userbyid(defaclrole) as chi, defaclnamespace::regnamespace::text as schema, defaclobjtype as tipo, defaclacl::text as acl from pg_default_acl order by 1, 2, 3") as $x) { echo $x->chi, " ", $x->schema, " ", $x->tipo, " ", $x->acl, PHP_EOL; }
      });

      $sec("CREATE sul database", function () use ($db, $roles) {
        foreach ($roles as $label => $name) {
          $r = $db->selectOne("select has_database_privilege(?, current_database(), ?) as h", [$name, "CREATE"]);
          echo $label, ": ", $r->h ? "SI" : "no", PHP_EOL;
        }
      });

      $sec("RLS per tabella", function () use ($db, $user, $uargs) {
        $rows = $db->select("select n.nspname || ? || c.relname as t, c.relrowsecurity as rls, c.relforcerowsecurity as forced from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind in (?, ?) and {$user} order by 1", array_merge([".", "r", "p"], $uargs));
        $tot = count($rows); $rls = 0; $force = 0; $noRls = [];
        foreach ($rows as $r) { if ($r->rls) { $rls++; } else { $noRls[] = $r->t; } if ($r->forced) { $force++; } }
        echo "tabelle: ", $tot, " con RLS: ", $rls, " con FORCE RLS: ", $force, " senza RLS: ", count($noRls), PHP_EOL;
        foreach ($rows as $r) { echo $r->t, " rls=", var_export($r->rls, true), " force=", var_export($r->forced, true), PHP_EOL; }
      });
      $db->rollBack();
    ' > "$F" 2>&1 || true
    prune_files db-proprieta
    echo "db-proprieta: salvato in $F"
    ;;
  revoca-gruppo|revoca-gruppo-esegui)
    # Lancia saas:db:revoke-group: «revoca-gruppo» = prova (--dry-run, nessuna scrittura), «revoca-gruppo-esegui» = reale, ma solo con
    # SAAS_DB_REVOKE_GROUP acceso. L'uscita va SOLO nel file 600 (ultimi 5): nel log pubblico solo «salvato in». Uscita 1 = errore, rifiuto o permessi rimasti; la prova esce 1 solo per errore tecnico.
    cd "$BASE/current"
    F="$(newfile revoca-gruppo)"
    OPT="--dry-run"; [ "$ACTION" = "revoca-gruppo-esegui" ] && OPT=""
    rc=0
    "$PHP" artisan saas:db:revoke-group $OPT > "$F" 2>&1 || rc=$?
    prune_files revoca-gruppo
    echo "$ACTION: salvato in $F"
    exit "$rc"
    ;;
  permessi-portale|permessi-portale-esegui)
    # Lancia saas:db:narrow-portal: «permessi-portale» = prova (--dry-run, nessuna scrittura), «permessi-portale-esegui» = reale, ma solo con
    # SAAS_DB_NARROW_PORTAL acceso. Non parte mai da un rilascio. L'uscita va SOLO nel file 600 (ultimi 5): nel log pubblico solo «salvato in»,
    # «fatto» o «da rivedere». Uscita 1 = interruttore spento, errore o verifica fallita (nessuna modifica).
    cd "$BASE/current"
    F="$(newfile permessi-portale)"
    OPT="--dry-run"; [ "$ACTION" = "permessi-portale-esegui" ] && OPT=""
    rc=0
    "$PHP" artisan saas:db:narrow-portal $OPT > "$F" 2>&1 || rc=$?
    prune_files permessi-portale
    echo "$ACTION: salvato in $F"
    if [ "$ACTION" = "permessi-portale-esegui" ]; then
      if [ "$rc" -eq 0 ]; then echo "permessi del portale: fatto"; else echo "permessi del portale: da rivedere, vedi il file" >&2; fi
    fi
    exit "$rc"
    ;;
  schema-public|schema-public-esegui)
    # Residui D3 (risposta del titolare 3/12/2026: PR sì, esecuzione solo col suo sì scritto): saas:db:public-schema.
    # «schema-public» = prova (--dry-run, solo conteggi); «schema-public-esegui» = reale, in una transazione con verifica,
    # dopo una copia dei permessi (copia-permessi) e con le istruzioni di ritorno in shared/ (600). Ritorno: schema-public-ripristina.
    cd "$BASE/current"
    F="$(newfile schema-public)"
    rc=0
    if [ "$ACTION" = "schema-public-esegui" ]; then
      C="$BASE/shared/copia-permessi-$(date -u +%Y%m%dT%H%M%S).sql"
      "$PHP" artisan saas:db:grants-copy "$C" >> "$F" 2>&1 || { echo "Copia dei permessi non riuscita: mi fermo." >&2; exit 1; }
      R="$BASE/shared/schema-public-ritorno-$(date -u +%Y%m%dT%H%M%S).json"
      "$PHP" artisan saas:db:public-schema --ritorno="$R" >> "$F" 2>&1 || rc=$?
      { ls -1t "$BASE"/shared/schema-public-ritorno-*.json 2>/dev/null || true; } | tail -n +6 | while read -r old; do rm -f "$old"; done
    else
      "$PHP" artisan saas:db:public-schema --dry-run >> "$F" 2>&1 || rc=$?
    fi
    prune_files schema-public
    # Solo conteggi (nessun nome): si possono mostrare nel log.
    grep -E "^(database|ripristinate)|non fatto|fatto|verifica" "$F" | grep -v "concesso da" || true
    echo "$ACTION: salvato in $F"
    exit "$rc"
    ;;
  schema-public-ripristina)
    # Ritorno di schema-public-esegui: esegue le istruzioni dell'ultimo file di ritorno, in una transazione.
    cd "$BASE/current"
    latest="$( { ls -1t "$BASE"/shared/schema-public-ritorno-*.json 2>/dev/null || true; } | head -1)"
    [ -n "$latest" ] || { echo "Nessun file di ritorno trovato." >&2; exit 1; }
    "$PHP" artisan saas:db:public-schema --ripristina="$latest"
    ;;
  copia-permessi)
    # Sola lettura: copia di tutti i permessi negli schemi del gestionale, come istruzioni GRANT, in un file 600 (nomi solo lì).
    # Nel log solo «salvato in» e i conteggi. Al massimo 5 copie.
    cd "$BASE/current"
    C="$BASE/shared/copia-permessi-$(date -u +%Y%m%dT%H%M%S).sql"
    "$PHP" artisan saas:db:grants-copy "$C"
    { ls -1t "$BASE"/shared/copia-permessi-*.sql 2>/dev/null || true; } | tail -n +6 | while read -r old; do rm -f "$old"; done
    echo "$ACTION: salvato in $C"
    ;;
  ripristina-copia-permessi)
    # Ritorno di una revoca: rimette i permessi dall ultima copia (copia-permessi), in una transazione per database.
    cd "$BASE/current"
    latest="$( { ls -1t "$BASE"/shared/copia-permessi-*.sql 2>/dev/null || true; } | head -1)"
    [ -n "$latest" ] || { echo "Nessuna copia dei permessi trovata." >&2; exit 1; }
    "$PHP" artisan saas:db:grants-copy --ripristina "$latest"
    ;;
  ripristina-permessi)
    # Rimette i permessi dall'ultimo file grants-backup-*.sql (comando di ritorno per permessi-db).
    cd "$BASE/current"
    latest="$(ls -1t "$BASE"/shared/grants-backup-*.sql 2>/dev/null | head -1)"
    [ -n "$latest" ] || { echo "Nessun file grants-backup trovato." >&2; exit 1; }
    GRANTS_BACKUP="$latest" "$PHP" artisan tinker --execute='
      $db = DB::connection("pgsql_owner");
      $n = 0;
      foreach (array_filter(array_map("trim", explode(";\n", (string) file_get_contents(getenv("GRANTS_BACKUP"))))) as $sql) { $db->statement($sql); $n++; }
      echo "Ripristinate ", $n, " concessioni dall ultimo file di copia", PHP_EOL;
    '
    ;;
  misure)
    # Sola lettura (H1): solo numeri e impostazioni, mai dati delle associazioni né segreti (niente indirizzi, utenti o
    # nomi dei database: i ruoli compaiono come app/owner/altro). Ogni sezione è a sé: se un dato non c'è o manca un
    # permesso scrive «non disponibile» e va avanti. Le tabelle di sistema pg_stat_* si leggono con il ruolo proprietario
    # (pgsql_owner, quello delle migrazioni); se non si apre si ripiega sul ruolo dell'app (pgsql).
    # Tutta l uscita va su file in shared/ (600): nel log solo il percorso.
    cd "$BASE/current"
    F="$(newfile misure)"
    "$PHP" artisan tinker --execute='
      $sec = function (string $title, Closure $f): void {
        echo PHP_EOL, "== ", $title, " ==", PHP_EOL;
        try { $f(); } catch (Throwable $e) { echo "non disponibile (", get_class($e), ")", PHP_EOL; }
      };
      $mb = fn ($b): string => round(((float) $b) / 1048576, 1) . " MB";
      $db = null; $dbName = "";
      foreach (["pgsql_owner", "pgsql"] as $n) {
        try { $c = DB::connection($n); $c->select("select 1"); $db = $c; $dbName = $n; break; } catch (Throwable $e) {}
      }
      $role = function (?string $u): string {
        foreach (["pgsql" => "app", "pgsql_owner" => "owner"] as $n => $label) { if ($u !== null && $u === config("database.connections." . $n . ".username")) { return $label; } }
        return "altro";
      };

      $sec("PHP (riga di comando)", function () {
        echo "versione: ", PHP_VERSION, "  sapi: ", PHP_SAPI, PHP_EOL;
        foreach (["memory_limit", "realpath_cache_size", "realpath_cache_ttl", "max_execution_time"] as $k) { echo $k, " = ", var_export(ini_get($k), true), PHP_EOL; }
        foreach (["opcache", "apcu"] as $ext) { echo "estensione ", $ext, ": ", extension_loaded($ext) ? "caricata" : "assente", PHP_EOL; }
        foreach (["opcache.enable", "opcache.enable_cli", "opcache.memory_consumption", "opcache.max_accelerated_files", "opcache.validate_timestamps", "opcache.revalidate_freq", "opcache.jit", "opcache.interned_strings_buffer", "apc.enabled", "apc.shm_size", "apc.enable_cli"] as $k) {
          $v = ini_get($k);
          echo $k, " = ", $v === false ? "non disponibile" : $v, PHP_EOL;
        }
      });

      $sec("PostgreSQL: impostazioni (connessione " . ($dbName ?: "nessuna") . ")", function () use ($db) {
        foreach ($db->select("select name, setting, unit from pg_settings where name in (?,?,?,?,?,?,?,?,?,?,?,?) order by name", ["server_version", "max_connections", "shared_buffers", "work_mem", "effective_cache_size", "random_page_cost", "jit", "ssl", "autovacuum", "maintenance_work_mem", "max_wal_size", "track_activity_query_size"]) as $r) {
          echo $r->name, " = ", $r->setting, $r->unit ? " " . $r->unit : "", PHP_EOL;
        }
      });

      $sec("PostgreSQL: connessioni in uso per ruolo (solo conteggi)", function () use ($db, $role) {
        $tot = 0;
        foreach ($db->select("select usename, coalesce(state, ?) as state, count(*) as n from pg_stat_activity where datname = current_database() group by 1, 2 order by 3 desc", ["senza stato"]) as $r) { echo $role($r->usename), " / ", $r->state, ": ", $r->n, PHP_EOL; $tot += (int) $r->n; }
        echo "totale su questo database: ", $tot, PHP_EOL;
        echo "totale sul server: ", $db->selectOne("select count(*) as n from pg_stat_activity")->n, PHP_EOL;
      });

      $sec("PostgreSQL: dimensione delle tabelle (prime 25)", function () use ($db, $mb) {
        foreach ($db->select("select n.nspname as s, c.relname as t, pg_total_relation_size(c.oid) as tot, pg_relation_size(c.oid) as tab, pg_indexes_size(c.oid) as idx from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind in (?, ?) and n.nspname not in (?, ?, ?) order by 3 desc limit 25", ["r", "p", "pg_catalog", "information_schema", "pg_toast"]) as $r) {
          echo $r->s, ".", $r->t, ": totale ", $mb($r->tot), ", tabella ", $mb($r->tab), ", indici ", $mb($r->idx), PHP_EOL;
        }
      });

      $sec("PostgreSQL: righe vive e morte, ultimo autovacuum (prime 25 per righe)", function () use ($db) {
        foreach ($db->select("select schemaname as s, relname as t, n_live_tup as live, n_dead_tup as dead, last_autovacuum as av, last_autoanalyze as aa, autovacuum_count as avn from pg_stat_user_tables order by n_live_tup desc limit 25") as $r) {
          echo $r->s, ".", $r->t, ": vive ", $r->live, ", morte ", $r->dead, ", autovacuum ", $r->av ?? "mai", " (", $r->avn, "), analyze ", $r->aa ?? "mai", PHP_EOL;
        }
      });

      $sec("PostgreSQL: indici (i 40 piu grandi; idx_scan = letture dall ultimo azzeramento delle statistiche)", function () use ($db, $mb) {
        echo "statistiche azzerate il: ", $db->selectOne("select coalesce(stats_reset::text, ?) as d from pg_stat_database where datname = current_database()", ["mai"])->d, PHP_EOL;
        foreach ($db->select("select schemaname as s, relname as t, indexrelname as i, idx_scan as n, pg_relation_size(indexrelid) as b from pg_stat_user_indexes order by 5 desc limit 40") as $r) {
          echo $r->s, ".", $r->i, " su ", $r->t, ": idx_scan ", $r->n, ", ", $mb($r->b), $r->n == 0 ? "  <-- mai letto" : "", PHP_EOL;
        }
      });

      $sec("PostgreSQL: pg_stat_statements (prime 10 per tempo totale, solo SELECT/INSERT/UPDATE/DELETE/WITH)", function () use ($db) {
        if (! $db->selectOne("select 1 as x from pg_extension where extname = ?", ["pg_stat_statements"])) { echo "estensione non installata", PHP_EOL; return; }
        foreach ($db->select("select calls, round(total_exec_time::numeric, 1) as tot, round(mean_exec_time::numeric, 2) as mean, rows, left(regexp_replace(query, ?, ?, ?), 110) as q from pg_stat_statements where dbid = (select oid from pg_database where datname = current_database()) and query ~* ? order by total_exec_time desc limit 10", ["\\s+", " ", "g", "^(select|insert|update|delete|with)"]) as $r) {
          echo "chiamate ", $r->calls, ", totale ", $r->tot, " ms, medio ", $r->mean, " ms, righe ", $r->rows, ": ", $r->q, PHP_EOL;
        }
      });

      $sec("Apertura di una connessione (10 aperture, media)", function () {
        $cfg = config("database.connections.pgsql");
        $host = (string) ($cfg["host"] ?? "");
        $port = (string) ($cfg["port"] ?? "5432");
        $kind = $host !== "" && $host[0] === "/" ? "socket" : (in_array($host, ["127.0.0.1", "localhost", "::1"], true) ? "locale" : "remoto");
        echo "database: ", $kind, ", sslmode configurato: ", $cfg["sslmode"] ?? "prefer", PHP_EOL;
        $time = function (string $label, string $dsnHost, string $ssl) use ($cfg, $port): void {
          $ms = [];
          try {
            for ($i = 0; $i < 10; $i++) {
              $t = hrtime(true);
              $pdo = new PDO("pgsql:host=" . $dsnHost . ";port=" . $port . ";dbname=" . $cfg["database"] . ($ssl !== "" ? ";sslmode=" . $ssl : ""), $cfg["username"], $cfg["password"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
              $pdo->query("select 1");
              $ms[] = (hrtime(true) - $t) / 1e6;
              $pdo = null;
            }
            echo $label, ": media ", round(array_sum($ms) / count($ms), 2), " ms (min ", round(min($ms), 2), ", max ", round(max($ms), 2), ")", PHP_EOL;
          } catch (Throwable $e) { echo $label, ": non disponibile (", get_class($e), ")", PHP_EOL; }
        };
        if ($kind === "socket") {
          $time("socket locale", $host, "");
        } else {
          $time("TCP come configurato", $host, (string) ($cfg["sslmode"] ?? "prefer"));
          if ($kind === "locale") { $time("TCP senza TLS (sslmode=disable)", $host, "disable"); }
          $found = false;
          foreach (["/var/run/postgresql", "/run/postgresql", "/tmp"] as $dir) {
            if (@file_exists($dir . "/.s.PGSQL." . $port)) { $time("socket locale", $dir, ""); $found = true; break; }
          }
          if (! $found) { echo "socket locale: non trovato nelle cartelle comuni", PHP_EOL; }
        }
      });

      $sec("Redis", function () {
        $uses = [config("cache.default"), config("queue.default"), config("session.driver")];
        echo "usato da cache/coda/sessione: ", in_array("redis", $uses, true) ? "si" : "no", PHP_EOL;
        if (! in_array("redis", $uses, true) && empty(config("database.redis.default.host"))) { echo "non configurato", PHP_EOL; return; }
        $con = Illuminate\Support\Facades\Redis::connection();
        $info = $con->info();
        $flat = [];
        array_walk_recursive($info, function ($v, $k) use (&$flat) { $flat[$k] = $v; });
        foreach (["used_memory", "maxmemory", "maxmemory_policy", "connected_clients"] as $k) { echo $k, " = ", $flat[$k] ?? "n.d.", PHP_EOL; }
        echo "chiavi (dbsize) = ", $con->dbsize(), PHP_EOL;
      });

      $sec("Coda (core.jobs)", function () use ($db) {
        $r = $db->selectOne("select count(*) as n, count(*) filter (where reserved_at is null) as waiting, min(created_at) as oldest from core.jobs");
        echo "righe in core.jobs: ", $r->n, " (in attesa ", $r->waiting, ")", PHP_EOL;
        echo "la piu vecchia da (minuti): ", $r->oldest === null ? "coda vuota" : max(0, intdiv(time() - (int) $r->oldest, 60)), PHP_EOL;
      });
    ' > "$F" 2>&1 || true
    prune_files misure
    echo "misure salvate in $F"
    ;;
  db-connection-limit-60|db-connection-limit-off)
    # Limite di connessioni del database del gestionale (ALTER DATABASE ... CONNECTION LIMIT), col ruolo proprietario
    # (pgsql_owner, quello delle migrazioni). Il limite vale per ogni ruolo non superutente di QUESTO database; gli altri
    # database (per associazione, supporto) non cambiano. random_page_cost e work_mem non si toccano.
    #   db-connection-limit-60   prima misura il picco (20 campioni, uno al secondo, tutti i ruoli, comprese queste
    #                            connessioni) e rifiuta se picco + margine di 10 (backup, ripristino, migrazioni al rilascio) supera 60
    #   db-connection-limit-off  comando inverso: CONNECTION LIMIT -1 (nessun limite)
    # Nel log solo l esito; numeri e ripartizione per ruolo vanno su file in shared/ (600).
    cd "$BASE/current"
    F="$(newfile limite-connessioni)"
    if [ "$ACTION" = "db-connection-limit-60" ]; then LIMIT=60; else LIMIT=-1; fi
    rc=0
    LIMIT="$LIMIT" MARGIN=10 "$PHP" artisan tinker --execute='
      $limit = (int) getenv("LIMIT"); $margin = (int) getenv("MARGIN");
      $db = DB::connection("pgsql_owner");
      $name = $db->selectOne("select current_database() as d")->d;
      $q = "\"".str_replace("\"", "\"\"", $name)."\"";
      $label = function (?string $u): string {
        foreach (["pgsql" => "app", "pgsql_owner" => "owner"] as $n => $l) { if ($u !== null && $u === config("database.connections." . $n . ".username")) { return $l; } }
        return "altro";
      };
      $before = (int) $db->selectOne("select datconnlimit as l from pg_database where datname = current_database()")->l;
      echo "limite prima: ", $before, PHP_EOL;
      echo "max_connections del server: ", $db->selectOne("select setting from pg_settings where name = ?", ["max_connections"])->setting, PHP_EOL;
      if ($limit > 0) {
        $peak = 0; $byRole = [];
        for ($i = 0; $i < 20; $i++) {
          $n = 0;
          foreach ($db->select("select usename, count(*) as n from pg_stat_activity where datname = current_database() group by 1") as $r) {
            $n += (int) $r->n; $k = $label($r->usename); $byRole[$k] = max($byRole[$k] ?? 0, (int) $r->n);
          }
          $peak = max($peak, $n);
          if ($i < 19) { sleep(1); }
        }
        foreach ($byRole as $k => $v) { echo "picco per ruolo ", $k, ": ", $v, PHP_EOL; }
        echo "picco misurato: ", $peak, " (20 campioni in 19 secondi), margine: ", $margin, PHP_EOL;
        if ($peak + $margin > $limit) { echo "RIFIUTATO: picco + margine supera ", $limit, PHP_EOL; echo "esito: rifiutato", PHP_EOL; exit(3); }
      }
      $db->statement("ALTER DATABASE {$q} CONNECTION LIMIT {$limit}");
      $after = (int) $db->selectOne("select datconnlimit as l from pg_database where datname = current_database()")->l;
      echo "limite dopo: ", $after, PHP_EOL;
      echo $after === $limit ? "esito: ok" : "esito: errore", PHP_EOL;
      exit($after === $limit ? 0 : 1);
    ' > "$F" 2>&1 || true
    # Il codice d uscita di tinker non e affidabile (psysh esce con 1 anche dopo exit(0)): l esito si legge dalla riga
    # marcatore finale scritta dal PHP. Senza marcatore (eccezione, connessione rifiutata) e ERRORE.
    if grep -qx 'esito: ok' "$F"; then rc=0
    elif grep -qx 'esito: rifiutato' "$F"; then rc=3
    else rc=1; fi
    prune_files limite-connessioni
    # Numeri (picco, limite prima e dopo, ruoli) solo nel file.
    if [ "$rc" -eq 0 ]; then echo "limite connessioni: applicato"
    elif [ "$rc" -eq 3 ]; then echo "limite connessioni: NON applicato (picco troppo alto)"
    else echo "limite connessioni: ERRORE"; fi
    echo "$ACTION: salvato in $F"
    exit "$rc"
    ;;
  demo-accendi-funzioni)
    # Solo demo (decisione dell'Audit del 30/11/2026, prova della titolare): accende moneta interna, corsi a lezioni,
    # cancellazioni e rimborsi, fondi dell'istruttore, rimborsi spese dei volontari (E8b). La produzione resta spenta.
    [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; }
    for v in SAAS_CREDITS SAAS_LESSONS_BILLING SAAS_REFUNDS SAAS_FUNDS SAAS_VOLUNTEER_REFUNDS SAAS_LEDGER_ATTACHMENTS SAAS_FUND_WATCH SAAS_PERSON_DELETE; do set_var "$v" true; done
    refresh
    F="$(newfile demo-accendi-funzioni)"
    for v in SAAS_CREDITS SAAS_LESSONS_BILLING SAAS_REFUNDS SAAS_FUNDS SAAS_VOLUNTEER_REFUNDS SAAS_LEDGER_ATTACHMENTS SAAS_FUND_WATCH SAAS_PERSON_DELETE; do echo "$v: $(onoff "$(get "$v")")"; done > "$F"
    prune_files demo-accendi-funzioni
    echo "demo-accendi-funzioni: eseguita."
    echo "demo-accendi-funzioni: salvato in $F"
    ;;
  demo-spegni-funzioni)
    [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; }
    for v in SAAS_CREDITS SAAS_LESSONS_BILLING SAAS_REFUNDS SAAS_FUNDS SAAS_VOLUNTEER_REFUNDS SAAS_LEDGER_ATTACHMENTS SAAS_FUND_WATCH SAAS_PERSON_DELETE; do set_var "$v" false; done
    refresh
    echo "demo-spegni-funzioni: eseguita."
    ;;
  accendi-funzioni)
    # Solo produzione, su ordine del titolare (2/12/2026, «accendi»): accende per tutte le associazioni il valore di partenza
    # di 7 funzioni. AssoCrediti resta solo per chi ha l'area soci nei piani Media e Grande (controllo nel codice). Spese ai
    # fondi e quadratura (SAAS_FUND_WATCH) NON si tocca: scelta di prodotto ancora aperta (Pro Fiscale nel plugin).
    # Le impostazioni della singola associazione (core.org_features, da «Gestisci SaaS») restano e vincono sul valore di
    # partenza: nel log solo i conteggi, senza nomi. Si spegne con spegni-funzioni.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    for v in $FEATURES_ON; do set_var "$v" true; done
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for v in $FEATURES_ON SAAS_FUND_WATCH; do echo "$v: $(onoff "$(get "$v")")"; done
    (cd "$BASE/current" && "$PHP" artisan tinker --execute='foreach (DB::connection("pgsql")->table("core.org_features")->selectRaw("feature, value, count(*) as n")->groupBy("feature", "value")->orderBy("feature")->get() as $r) { echo "impostazione di singola associazione: ", $r->feature, " = ", $r->value, " (", $r->n, ")", PHP_EOL; }' 2>/dev/null) || true
    echo "accendi-funzioni: eseguita."
    ;;
  spegni-funzioni)
    # Solo produzione: rimette spente tutte le 8 funzioni come valore di partenza (le impostazioni per associazione restano).
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    for v in $FEATURES_ON SAAS_FUND_WATCH; do set_var "$v" false; done
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for v in $FEATURES_ON SAAS_FUND_WATCH; do echo "$v: $(onoff "$(get "$v")")"; done
    echo "spegni-funzioni: eseguita."
    ;;
  accendi-contabilita|demo-accendi-contabilita)
    # Ordine del titolare in chat il 9/12/2026 («Sì, accendi tutto»): accende come valore di partenza partita doppia,
    # entrate e rimborsi per competenza, regola dei fondi, cassa e competenza, sospensione dei soci; dal 9/12 anche spese ai fondi e quadratura (FUND_WATCH). Regole DA FAR
    # CONTROLLARE AI CONSULENTI. Le impostazioni della singola associazione (core.org_features) restano e vincono.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    for v in $ACCOUNTING_ON; do set_var "$v" true; done
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for v in $ACCOUNTING_ON SAAS_FUNDS SAAS_VOLUNTEER_REFUNDS; do echo "$v: $(onoff "$(get "$v")")"; done
    echo "$ACTION: eseguita."
    ;;
  spegni-contabilita|demo-spegni-contabilita)
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    for v in $ACCOUNTING_ON; do set_var "$v" false; done
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for v in $ACCOUNTING_ON; do echo "$v: $(onoff "$(get "$v")")"; done
    echo "$ACTION: eseguita."
    ;;
  fondi-riapri-annullati|demo-fondi-riapri-annullati)
    # Una volta dopo l'accensione della regola dei fondi (sì del titolare del 9/12/2026): riapre i fondi chiusi da un
    # rimborso poi annullato; dove è già fatto, o con la regola spenta, si salta da solo. Dettaglio per associazione solo
    # su file 600; nel log pubblico solo i totali.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    cd "$BASE/current"
    F="$(newfile fondi-riapri-annullati)"
    rc=0
    "$PHP" artisan saas:funds:reopen-voided > "$F" 2>&1 || rc=$?
    prune_files fondi-riapri-annullati
    echo "associazioni con fondi riaperti: $(grep -c 'fondi riaperti' "$F" || true); fondi riaperti in tutto: $(grep -o '[0-9]* fondi riaperti' "$F" | awk '{s+=$1} END {print s+0}'); righe con errore: $(grep -cv "fondi riaperti" "$F" || true)"
    echo "$ACTION: salvato in $F"
    exit "$rc"
    ;;
  fiscale-controllo|demo-fiscale-controllo)
    # Sola lettura (richiesta del Fiscale dopo l'accensione del 9/12/2026): saas:fiscal:check su tutte le associazioni.
    # Importi e id solo nel file 600; nel log pubblico solo le righe «RIEPILOGO:» (conteggi, mai importi) e il numero
    # di errori nel log di Laravel dal 9/12/2026 sulle classi della contabilità avanzata.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    cd "$BASE/current"
    F="$(newfile fiscale-controllo)"
    rc=0
    "$PHP" artisan saas:fiscal:check --since=2026-12-09 > "$F" 2>&1 || rc=$?
    prune_files fiscale-controllo
    grep -E '^RIEPILOGO:' "$F" | grep -vE '[0-9]+[.,][0-9]{2}' | cut -c1-200 || true
    for c in FundService AccountingViews RefundAccruals IncomeAccrual SuspensionService ReverseChargeYearClose; do
      n="$(grep -hE '^\[(2026-12-(09|[12][0-9]|3[01])|202[7-9]-)' "$BASE/shared/storage/logs/"*.log 2>/dev/null | grep -E 'ERROR|CRITICAL' | grep -c "$c" || true)"
      echo "errori nel log dal 9/12 con $c: ${n:-0}"
    done
    echo "$ACTION: salvato in $F"
    exit "$rc"
    ;;
  accendi-cancellazione-documenti|demo-accendi-cancellazione-documenti|spegni-cancellazione-documenti|demo-spegni-cancellazione-documenti)
    # Sì scritto del titolare in chat del 9/12/2026 («Sì, accendila»), dopo le prove a vuoto mandate ad Audit: accende
    # SAAS_ADDON_PURGE, cioè avvisi e cancellazione dei documenti a fine conservazione (saas:documents:expire) e dei dati
    # degli add-on tolti da 12 mesi (saas:addons:retire). Prima la demo, poi la produzione. spegni-* la rimette spenta.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    case "$ACTION" in *accendi-*) set_var SAAS_ADDON_PURGE true ;; *) set_var SAAS_ADDON_PURGE false ;; esac
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    var_state bool SAAS_ADDON_PURGE "$(get SAAS_ADDON_PURGE)"
    echo "$ACTION: eseguita."
    ;;
  documenti-esito)
    # Solo produzione, sola lettura: cosa hanno fatto i giri notturni dei documenti a fine conservazione e degli add-on
    # tolti (nella demo non girano: DemoSchedule). Nel log pubblico solo conteggi e righe RIEPILOGO, mai associazioni.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    cd "$BASE/current"
    var_state bool SAAS_ADDON_PURGE "$(get SAAS_ADDON_PURGE)"
    "$PHP" artisan tinker --execute='
      $d = DB::connection("pgsql")->table("core.document_expiry");
      echo "ESITO documenti: enti avvisati in attesa ", (clone $d)->whereNotNull("noticed_at")->count(), "; enti con file cancellati ", (clone $d)->whereNotNull("purged_at")->count(), PHP_EOL;
      $a = DB::connection("pgsql")->table("core.addon_retirements");
      echo "ESITO add-on tolti: segnati ", (clone $a)->count(), "; avvisati ", (clone $a)->where(fn ($q) => $q->whereNotNull("notified_30")->orWhereNotNull("notified_7"))->count(), "; cancellati ", (clone $a)->whereNotNull("purged_at")->count(), PHP_EOL;
      echo "ORA ", now()->format("Y-m-d H:i"), " ", config("app.timezone"), PHP_EOL;
    ' 2>&1 | grep -E '^(ESITO|ORA)|Exception' | cut -c1-200 || true
    D="$(TZ=Europe/Rome date +%F)"
    L="$(grep -hE "^\[$D" "$BASE/shared/storage/logs/"*.log 2>/dev/null | grep -E 'ERROR|CRITICAL' || true)"
    echo "errori nel log di oggi: $(printf '%s' "$L" | grep -c . || true); tra l'1 e le 2: $(printf '%s' "$L" | grep -cE "^\[$D[ T]01:" || true)"
    G="$BASE/shared/storage/logs/documents-expire.log"
    if [ -f "$G" ]; then
      echo "ultimo giro scritto: $(date -r "$G" '+%Y-%m-%d %H:%M %Z')"
      grep -E '^RIEPILOGO' "$G" | tail -2 | cut -c1-240 || true
    else
      echo "documents-expire.log: non c'è ancora (nasce al primo giro dopo il rilascio)."
    fi
    ;;
  documenti-prova|demo-documenti-prova)
    # Sola lettura (piano «conservazione documenti», decisioni del titolare del 9/12/2026): prova a vuoto della scadenza
    # dei file dei documenti, anche a interruttore spento. Una riga per ente (id e numeri) solo nel file 600; nel log
    # pubblico solo le righe RIEPILOGO con i totali.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    cd "$BASE/current"
    F="$(newfile documenti-prova)"
    rc=0
    "$PHP" artisan saas:documents:expire --dry-run > "$F" 2>&1 || rc=$?
    prune_files documenti-prova
    grep -E '^RIEPILOGO' "$F" | cut -c1-240 || true
    var_state bool SAAS_ADDON_PURGE "$(get SAAS_ADDON_PURGE)"
    echo "$ACTION: salvato in $F"
    exit "$rc"
    ;;
  accendi-regole-fiscali|demo-accendi-regole-fiscali|spegni-regole-fiscali|demo-spegni-regole-fiscali|accendi-relazione-missione|demo-accendi-relazione-missione|spegni-relazione-missione|demo-spegni-relazione-missione)
    # Sì del titolare del 9/12/2026 (riferito alla lettera da Audit): prima le Regole fiscali (senza scelte salvate valgono
    # i valori di legge), poi la Relazione di missione (Mod. C, visibile solo con la partita doppia). Regole DA FAR
    # CONTROLLARE AI CONSULENTI. Le impostazioni della singola associazione (core.org_features) restano e vincono.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    case "$ACTION" in *regole-fiscali) v=SAAS_FISCAL_RULES ;; *) v=SAAS_MISSION_REPORT ;; esac
    case "$ACTION" in *accendi-*) set_var "$v" true ;; *) set_var "$v" false ;; esac
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for x in SAAS_FISCAL_RULES SAAS_MISSION_REPORT SAAS_DOUBLE_ENTRY; do echo "$x: $(onoff "$(get "$x")")"; done
    echo "$ACTION: eseguita."
    ;;
  funzioni-stato|demo-funzioni-stato)
    # Sola lettura: acceso/spento di ogni interruttore di funzione (mai valori: var_state stampa solo i booleani).
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    for v in SAAS_ACCOUNTING_VIEWS SAAS_AI_BYOK SAAS_AI_QUESTIONS SAAS_ASSOCIATION_LIFE SAAS_BACKUP_EXTERNAL SAAS_BUDGET SAAS_CLOUD_COPY SAAS_COMMUNICATIONS SAAS_CREDITS SAAS_DOUBLE_ENTRY SAAS_EINVOICE SAAS_FISCAL_RULES SAAS_FIVE_PER_MILLE SAAS_FUNDS SAAS_FUND_RULE SAAS_FUND_WATCH SAAS_INCOME_ACCRUAL SAAS_LEDGER_ATTACHMENTS SAAS_LESSONS_BILLING SAAS_MEMBER_APP SAAS_MEMBER_SUSPENSION SAAS_MISSION_REPORT SAAS_PERSON_DELETE SAAS_PRODUCT_COUNTERS SAAS_PROVISIONAL_STATEMENT SAAS_REFUNDS SAAS_REFUND_ACCRUAL SAAS_REQUIRE_TWO_FACTOR SAAS_SHIFTS SAAS_SITE SAAS_SPORT SAAS_VAT_REGISTERS SAAS_VOLUNTEER_REFUNDS SAAS_L398 SAAS_COURSE_DUES SAAS_PRIVACY_NOTICE SAAS_SUMUP SAAS_BOOKING_HOLDS SAAS_RESOURCE_MAILS SAAS_PUBLIC_REQUESTS SAAS_EVENT_STAFF SAAS_CUSTOM_TEXTS; do
      var_state bool "$v" "$(get "$v")"
    done
    (cd "$BASE/current" && "$PHP" artisan tinker --execute='foreach (DB::connection("pgsql")->table("core.org_features")->selectRaw("feature, value, count(*) as n")->groupBy("feature", "value")->orderBy("feature")->get() as $r) { echo "impostazione di singola associazione: ", $r->feature, " = ", $r->value, " (", $r->n, ")", PHP_EOL; }' 2>/dev/null) || true
    ;;
  accendi-iva|accendi-l398|accendi-cinque-per-mille-tutti|accendi-budget|accendi-rendiconto-provvisorio|accendi-sport|accendi-vita-associativa|accendi-fattura|accendi-archivio-fatture|accendi-sito|accendi-turni|spegni-iva|spegni-l398|spegni-cinque-per-mille-tutti|spegni-budget|spegni-rendiconto-provvisorio|spegni-sport|spegni-vita-associativa|spegni-fattura|spegni-archivio-fatture|spegni-sito|spegni-turni|demo-accendi-iva|demo-accendi-l398|demo-accendi-cinque-per-mille-tutti|demo-accendi-budget|demo-accendi-rendiconto-provvisorio|demo-accendi-sport|demo-accendi-vita-associativa|demo-accendi-fattura|demo-accendi-archivio-fatture|demo-accendi-sito|demo-accendi-turni|demo-spegni-iva|demo-spegni-l398|demo-spegni-cinque-per-mille-tutti|demo-spegni-budget|demo-spegni-rendiconto-provvisorio|demo-spegni-sport|demo-spegni-vita-associativa|demo-spegni-fattura|demo-spegni-archivio-fatture|demo-spegni-sito|demo-spegni-turni)
    # Sì del titolare del 9/12/2026 (riferito alla lettera da Audit: «attiviamo tutto quello che è pronto, tanto non siamo
    # in vendita»): valore di partenza globale di una funzione alla volta. Le impostazioni della singola associazione
    # (core.org_features) restano e vincono. NON qui: SMS, newsletter, app soci, conteggi d'uso, copia esterna, ritiro dati.
    case "$ACTION" in
      demo-*) [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; } ;;
      *) [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; } ;;
    esac
    slug="${ACTION#demo-}"; slug="${slug#accendi-}"; slug="${slug#spegni-}"
    case "$slug" in
      iva) v=SAAS_VAT_REGISTERS ;; l398) v=SAAS_L398 ;; cinque-per-mille-tutti) v=SAAS_FIVE_PER_MILLE ;;
      budget) v=SAAS_BUDGET ;; rendiconto-provvisorio) v=SAAS_PROVISIONAL_STATEMENT ;; sport) v=SAAS_SPORT ;;
      vita-associativa) v=SAAS_ASSOCIATION_LIFE ;; fattura) v=SAAS_EINVOICE ;; archivio-fatture) v=SAAS_EINVOICE_ARCHIVE ;;
      sito) v=SAAS_SITE ;; turni) v=SAAS_SHIFTS ;;
      *) echo "Funzione sconosciuta." >&2; exit 1 ;;
    esac
    case "$ACTION" in *accendi-*) set_var "$v" true ;; *) set_var "$v" false ;; esac
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    echo "$v: $(onoff "$(get "$v")")"
    echo "$ACTION: eseguita."
    ;;
  accendi-ai-propria|spegni-ai-propria)
    # Solo produzione. Sì scritto del titolare nella chat del Gestionale il 15/12/2026 («Sì, accendila»): AI con la propria
    # chiave (SAAS_AI_BYOK), perché il Sito scrive le pagine solo con la chiave dell'ente. Chi ha un abbonamento la vede solo
    # con il pacchetto gratuito ai_byok, ancora nascosto nel listino. SAAS_AI_QUESTIONS (domande sui dati) NON si tocca.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    case "$ACTION" in accendi-*) set_var SAAS_AI_BYOK true ;; *) set_var SAAS_AI_BYOK false ;; esac
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for v in SAAS_AI_BYOK SAAS_AI_QUESTIONS; do var_state bool "$v" "$(get "$v")"; done
    echo "$ACTION: eseguita."
    ;;
  demo-accendi-novita|demo-spegni-novita)
    # SOLO demo. Sì del titolare del 15/12/2026 (riferito alla lettera da Audit: «Sì, accendi»), per il giro a schermo:
    # promemoria dei corsi, informativa privacy, posti da pagare in tempo, email delle risorse, staff degli eventi.
    # NON qui: SumUp, richieste dal sito, testi personalizzati, comunicazioni, app dei soci. In produzione non esiste.
    [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; }
    for v in SAAS_COURSE_DUES SAAS_PRIVACY_NOTICE SAAS_BOOKING_HOLDS SAAS_RESOURCE_MAILS SAAS_EVENT_STAFF; do
      case "$ACTION" in demo-accendi-*) set_var "$v" true ;; *) set_var "$v" false ;; esac
    done
    refresh
    (cd "$BASE/current" && "$PHP" artisan queue:restart >/dev/null 2>&1) || true
    for v in SAAS_COURSE_DUES SAAS_PRIVACY_NOTICE SAAS_BOOKING_HOLDS SAAS_RESOURCE_MAILS SAAS_EVENT_STAFF; do echo "$v: $(onoff "$(get "$v")")"; done
    echo "$ACTION: eseguita."
    ;;
  prova-crea-associazione)
    # Solo produzione, su ordine del titolare (1/12/2026): crea l'associazione di prova «PROVA – non cliente»
    # (prova-non-cliente) e manda l'invito al titolare. Nome e sottodominio fissi; se esiste già non fa nulla.
    # L'email dell'invito è il primo indirizzo di SAAS_STAFF_SUPER_ADMINS sul server: non passa dal workflow, il cui log
    # è pubblico. Il risultato va su file, non nel log.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    OWNER="$(get SAAS_STAFF_SUPER_ADMINS | cut -d, -f1 | tr -d ' ')"
    [ -n "$OWNER" ] || { echo "SAAS_STAFF_SUPER_ADMINS è vuota: nessun indirizzo per l'invito." >&2; exit 1; }
    F="$(newfile prova-crea-associazione)"
    EXISTS="$(cd "$BASE/current" && "$PHP" artisan tinker --execute='echo DB::connection("pgsql")->table("core.orgs")->where("slug", "prova-non-cliente")->exists() ? "si" : "no";' 2>/dev/null | tail -1)"
    if [ "$EXISTS" = "no" ]; then
      # Il sottodominio è comunque unico (core.orgs.slug): due lanci insieme non creano due associazioni.
      (cd "$BASE/current" && "$PHP" artisan saas:org:create "PROVA – non cliente" prova-non-cliente "$OWNER" "Titolare") >"$F" 2>&1 \
        && echo "prova-crea-associazione: creata, invito mandato al primo super amministratore." \
        || { echo "prova-crea-associazione: non riuscita, dettagli in $F" >&2; exit 1; }
    elif [ "$EXISTS" = "si" ]; then
      echo "prova-crea-associazione: l'associazione prova-non-cliente esiste già, nulla da fare."
    else
      echo "prova-crea-associazione: non sono riuscito a controllare se esiste già: nulla fatto." >&2; exit 1
    fi
    prune_files prova-crea-associazione
    ;;
  prova-area-soci)
    # Solo produzione, su ordine del titolare (1/12/2026): pacchetto Area soci all'associazione di prova
    # «PROVA – non cliente», e a nessun'altra (saas:org:prova-area-soci, senza argomenti; riga nel registro della piattaforma).
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    F="$(newfile prova-area-soci)"
    (cd "$BASE/current" && "$PHP" artisan saas:org:prova-area-soci) >"$F" 2>&1 \
      && echo "prova-area-soci: fatto (dettagli in $F)." \
      || { echo "prova-area-soci: non riuscita, dettagli in $F" >&2; exit 1; }
    prune_files prova-area-soci
    ;;
  jolly-area-soci)
    # Solo produzione, sì del titolare (2/12/2026, «si ok il jolly»): sottodominio jolly *.associazionesemplice.it sulla
    # cartella pubblica del gestionale (area soci di ogni cliente: <slug>.associazionesemplice.it/area), poi AutoSSL.
    # I sottodomini espliciti restano e vincono sul jolly. Nome fisso; se esiste già non lo ricrea. Dettaglio su file.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    command -v uapi >/dev/null 2>&1 || { echo "jolly-area-soci: uapi non disponibile: va fatto da cPanel." >&2; exit 1; }
    F="$(newfile jolly-area-soci)"
    DOCROOT="${BASE#"$HOME"/}/current/public"
    LIST="$(uapi --output=json DomainInfo list_domains 2>&1 || true)"
    printf '%s\n' "$LIST" >>"$F"
    if printf '%s' "$LIST" | grep -q '"\*\.associazionesemplice\.it"'; then
      echo "jolly-area-soci: il jolly esiste già."
    else
      ADD="$(uapi --output=json SubDomain addsubdomain domain='*' rootdomain=associazionesemplice.it dir="$DOCROOT" 2>&1 || true)"
      printf '%s\n' "$ADD" >>"$F"
      if printf '%s' "$ADD" | grep -q '"status":1'; then
        echo "jolly-area-soci: creato su $DOCROOT."
      else
        echo "jolly-area-soci: cPanel non l'ha creato, dettagli in $F" >&2; exit 1
      fi
    fi
    uapi --output=json SSL start_autossl_check >>"$F" 2>&1 && echo "jolly-area-soci: controllo AutoSSL avviato." \
      || echo "jolly-area-soci: AutoSSL non avviato da qui, dettagli in $F."
    prune_files jolly-area-soci
    ;;
  prova-sottodominio-togli)
    # Solo produzione (2/12/2026, passo 5 del piano del jolly): toglie il sottodominio esplicito
    # prova-non-cliente.associazionesemplice.it, così l'associazione di prova passa dal jolly. Nome fisso; si ricrea con
    # prova-sottodominio. Non tocca nessun altro sottodominio.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    F="$(newfile prova-sottodominio-togli)"
    SUB="prova-non-cliente.associazionesemplice.it"
    DEL="$( (uapi --output=json SubDomain delete_subdomain domain="$SUB" 2>&1) || true)"
    printf '%s\n' "$DEL" >>"$F"
    if printf '%s' "$DEL" | grep -q '"status":1'; then
      echo "prova-sottodominio-togli: tolto."
    else
      DEL2="$( (cpapi2 --output=json SubDomain delsubdomain domain="$SUB" 2>&1) || true)"
      printf '%s\n' "$DEL2" >>"$F"
      if printf '%s' "$DEL2" | grep -qE '"result":1|"result":"1"'; then
        echo "prova-sottodominio-togli: tolto."
      else
        echo "prova-sottodominio-togli: cPanel non l'ha tolto, dettagli in $F" >&2; exit 1
      fi
    fi
    prune_files prova-sottodominio-togli
    ;;
  prova-sottodominio)
    # Solo produzione, su ordine del titolare (1/12/2026, «ssh»): il sottodominio dell'area soci dell'associazione di
    # prova, prova-non-cliente.associazionesemplice.it, sulla cartella pubblica del gestionale, poi il certificato AutoSSL.
    # Nome fisso: nessun altro sottodominio. Se esiste già non lo ricrea. Il dettaglio di cPanel va su file.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    command -v uapi >/dev/null 2>&1 || { echo "prova-sottodominio: uapi non disponibile su questo account: va fatto da cPanel." >&2; exit 1; }
    F="$(newfile prova-sottodominio)"
    DOCROOT="${BASE#"$HOME"/}/current/public"
    if uapi --output=json DomainInfo list_domains >>"$F" 2>&1 && grep -q '"prova-non-cliente.associazionesemplice.it"' "$F"; then
      echo "prova-sottodominio: il sottodominio esiste già."
    else
      ADD="$(uapi --output=json SubDomain addsubdomain domain=prova-non-cliente rootdomain=associazionesemplice.it dir="$DOCROOT" 2>&1 || true)"
      printf '%s\n' "$ADD" >>"$F"
      if printf '%s' "$ADD" | grep -q '"status":1'; then
        echo "prova-sottodominio: creato su $DOCROOT."
      else
        echo "prova-sottodominio: cPanel non l'ha creato, dettagli in $F" >&2; exit 1
      fi
    fi
    uapi --output=json SSL start_autossl_check >>"$F" 2>&1 && echo "prova-sottodominio: controllo AutoSSL avviato (il certificato arriva in alcuni minuti)." \
      || echo "prova-sottodominio: AutoSSL non avviato da qui, dettagli in $F (parte comunque da solo nel giro notturno)."
    prune_files prova-sottodominio
    ;;
  prova-fatture)
    # Solo produzione, su ordine del titolare (3/12/2026, «fai la prova fatture»): una fattura inventata dell'associazione
    # di prova (prova-non-cliente) passa dal ponte del portale (simulato) fino all'esito. Fattura elettronica e ponte del
    # portale restano accesi solo per la durata del comando, e il pacchetto Fattura elettronica (saas:org:prova-fatture,
    # solo prova-non-cliente, sì del titolare dello stesso giorno) c'è solo per quella durata: all'uscita, anche in caso
    # di errore, si toglie il pacchetto e si rimettono spenti SAAS_EINVOICE=false e SAAS_EINVOICE_BRIDGE=fake.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    einvoice_off() {
      (cd "$BASE/current" && "$PHP" artisan saas:org:prova-fatture --togli) || echo "prova-fatture: pacchetto NON tolto, va tolto a mano." >&2
      set_var SAAS_EINVOICE false; set_var SAAS_EINVOICE_BRIDGE fake; refresh
      echo "prova-fatture: rimesse spente. SAAS_EINVOICE: $(onoff "$(get SAAS_EINVOICE)"), ponte: $(get SAAS_EINVOICE_BRIDGE)"
    }
    trap einvoice_off EXIT
    (cd "$BASE/current" && "$PHP" artisan saas:org:prova-fatture) || { echo "prova-fatture: pacchetto non dato, mi fermo." >&2; exit 1; }
    set_var SAAS_EINVOICE true; set_var SAAS_EINVOICE_BRIDGE portal; refresh
    (cd "$BASE/current" && "$PHP" artisan saas:einvoice:trial prova-non-cliente --waits=15) && echo "prova-fatture: esito positivo." \
      || echo "prova-fatture: esito negativo (vedi sopra)."
    ;;
  accendi-cinque-per-mille|spegni-cinque-per-mille)
    # Solo produzione. Risposta del titolare del 3/12/2026 (supera il «Sì, accendi» per tutte): il 5 per mille si accende
    # SOLO per l'associazione di prova «PROVA – non cliente»; il valore globale SAAS_FIVE_PER_MILLE resta spento e non si
    # tocca. spegni-cinque-per-mille la rimette a seguire il globale.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    OPT=""; [ "$ACTION" = spegni-cinque-per-mille ] && OPT="--togli"
    (cd "$BASE/current" && "$PHP" artisan saas:org:prova-funzione five_per_mille $OPT) || { echo "$ACTION: non riuscita." >&2; exit 1; }
    echo "SAAS_FIVE_PER_MILLE (globale): $(onoff "$(get SAAS_FIVE_PER_MILLE)")"
    echo "$ACTION: eseguita."
    ;;
  sito-prova-stato)
    # Solo produzione, sola lettura (richiesta della sessione Sito, 9/12/2026): perché il sito pilota «prova-pilota»
    # risponde 404. Nome fisso. Nel log pubblico solo sì/no; nessun id, nessun nome; le righe del log degli errori su file.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    cd "$BASE/current"
    "$PHP" artisan tinker --execute='
      $yn = fn (bool $b): string => $b ? "sì" : "no";
      $c = DB::connection("pgsql");
      $p = $c->table("core.published_sites")->where("subdomain", "prova-pilota")->first(["site_id", "org_id", "published_at"]);
      echo "1 riga in core.published_sites: ".$yn($p !== null).($p !== null && $p->published_at !== null ? " (pubblicato il ".substr((string) $p->published_at, 0, 16).")" : ""), PHP_EOL;
      if ($p === null) { return; }
      $o = $c->table("core.orgs")->where("id", $p->org_id)->first(["status", "deleted_at"]);
      echo "2 ente attivo e non cancellato: ".$yn($o !== null && $o->status === "active" && $o->deleted_at === null), PHP_EOL;
      $on = app(App\Modules\Core\Contracts\AddOns::class)->enabled(App\Modules\Core\Contracts\Feature::Site, $p->org_id);
      $pk = app(App\Modules\Portale\Contracts\Entitlements::class)->for($p->org_id)->has(App\Modules\Portale\Contracts\Package::Site);
      echo "3a interruttore Sito per l ente: ".$yn($on), PHP_EOL, "3b pacchetto Sito nei diritti: ".$yn($pk), PHP_EOL;
      $s = app(App\Modules\Core\Contracts\OrgContext::class)->run($p->org_id, fn () => DB::connection(app(App\Modules\Core\Contracts\OrgContext::class)->require()->connection)->table("app.sites")->where("id", $p->site_id)->first(["status", "published_version_id"]));
      echo "4 sito pubblicato con versione: ".$yn($s !== null && $s->status === "published" && $s->published_version_id !== null).($s !== null ? " (stato ".$s->status.")" : " (sito non trovato)"), PHP_EOL;
    ' 2>&1 | grep -E "^[1-4]|Error|Exception" | cut -c1-200 || true
    F="$(newfile sito-prova-stato)"
    grep -hE "ERROR|CRITICAL" "$BASE/shared/storage/logs/"*.log 2>/dev/null | grep -iE "sit[oe]" | tail -20 | cut -c1-400 > "$F" || true
    echo "errori del log che parlano di siti: $(wc -l < "$F") righe, salvate in $F"
    prune_files sito-prova-stato
    ;;
  sito-prova-elimina|sito-prova-elimina-esegui)
    # Solo produzione. Ordine del titolare del 15/12/2026 («Elimina il vecchio Prova»): il vecchio sito dell'associazione di
    # prova «PROVA – non cliente» occupa l'unico posto del piano. Ente e sito fissi. Senza «-esegui» conta e basta.
    # Si ferma se l'ente è legato al portale, se il sito non è suo, se non è ritirato o se ha un indirizzo proprio.
    # Prima di eliminare salva righe e versioni in un file (600): i file delle immagini invece non si recuperano.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    F="$(newfile sito-prova-elimina)"
    RUN=no; [ "$ACTION" = sito-prova-elimina-esegui ] && RUN=si
    (cd "$BASE/current" && SITO_PROVA_RUN="$RUN" SITO_PROVA_COPIA="$F" "$PHP" artisan tinker --execute='
      $id = "01a25c43-c68d-795c-aeb6-ba641be22187";
      $pg = DB::connection("pgsql");
      $org = $pg->table("core.orgs")->where("slug", "prova-non-cliente")->whereNull("deleted_at")->first(["id", "portal_ref"]);
      if ($org === null || $org->portal_ref !== null) { echo "ESITO fermo: ente di prova assente o legato al portale", PHP_EOL; return; }
      app(App\Modules\Core\Contracts\OrgContext::class)->run($org->id, function () use ($id, $pg, $org): void {
        $site = App\Modules\Sito\Models\Site::query()->find($id);
        if ($site === null) { echo "ESITO fermo: il sito non c è (già eliminato?)", PHP_EOL; return; }
        $versions = App\Modules\Sito\Models\SiteVersion::query()->where("site_id", $id)->get();
        $assets = App\Modules\Sito\Models\SiteAsset::query()->where("site_id", $id)->get();
        echo "siti dell ente: ", App\Modules\Sito\Models\Site::query()->count(), "; stato del sito: ", $site->status, "; versioni: ", $versions->count(), "; immagini: ", $assets->count(), PHP_EOL;
        if ($site->status !== "offline" || $site->custom_domain !== null) { echo "ESITO fermo: il sito non è ritirato o ha un indirizzo proprio", PHP_EOL; return; }
        if (getenv("SITO_PROVA_RUN") !== "si") { echo "ESITO prova a vuoto: si può eliminare", PHP_EOL; return; }
        $copy = json_encode(["site" => $site->getAttributes(), "versions" => $versions->map->getAttributes(), "assets" => $assets->map->getAttributes()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (file_put_contents((string) getenv("SITO_PROVA_COPIA"), $copy) !== strlen($copy)) { echo "ESITO fermo: copia non salvata", PHP_EOL; return; }
        app(App\Modules\Sito\Services\SiteService::class)->delete($site);
        $pg->table("core.platform_audit")->insert(["id" => (string) Str::uuid7(), "staff_id" => null, "action" => "trial_site.deleted", "subject" => $org->id, "details" => json_encode(["site" => $id, "slug" => "prova-non-cliente"], JSON_THROW_ON_ERROR), "ip" => null, "created_at" => now()]);
        echo "ESITO eliminato; siti dell ente: ", App\Modules\Sito\Models\Site::query()->count(), PHP_EOL;
      });
    ') >"$F.log" 2>&1 || true
    chmod 600 "$F.log"
    grep -E "^(siti dell ente|ESITO)" "$F.log" || { echo "$ACTION: non riuscita, dettagli in $F.log" >&2; exit 1; }
    if [ "$RUN" = si ]; then grep -q "^ESITO eliminato" "$F.log" || exit 1; echo "copia salvata in $F"; else rm -f "$F" "$F.log"; fi
    ;;
  accendi-sito-prova|spegni-sito-prova)
    # Solo produzione. Decisione del titolare del 3/12/2026 («le due di gestionale procediamo», punto 5): il Sito acceso
    # SOLO per l'associazione di prova «PROVA – non cliente» (sito pilota); SAAS_SITE globale resta spento e non si tocca.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    OPT=""; [ "$ACTION" = spegni-sito-prova ] && OPT="--togli"
    (cd "$BASE/current" && "$PHP" artisan saas:org:prova-funzione site $OPT) || { echo "$ACTION: non riuscita." >&2; exit 1; }
    echo "SAAS_SITE (globale): $(onoff "$(get SAAS_SITE)")"
    echo "$ACTION: eseguita."
    ;;
  accendi-ai-prova|spegni-ai-prova)
    # Solo produzione. Sì scritto del titolare nella chat del Gestionale il 15/12/2026 («Sì, accendila»): AI con la propria
    # chiave SOLO per l'associazione di prova «PROVA – non cliente», che non ha il pacchetto ai_byok (nascosto nel listino),
    # così il titolare può inserire la sua chiave. Il valore globale e i pacchetti non si toccano.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    OPT=""; [ "$ACTION" = spegni-ai-prova ] && OPT="--togli"
    (cd "$BASE/current" && "$PHP" artisan saas:org:prova-funzione ai_byok $OPT) || { echo "$ACTION: non riuscita." >&2; exit 1; }
    echo "$ACTION: eseguita."
    ;;
  accendi-turni-prova|spegni-turni-prova)
    # Solo produzione. Sì scritto del titolare il 4/12/2026 nella chat del Gestionale («Sì, solo prova»): orari e turni di
    # eventi e corsi accesi SOLO per l'associazione di prova «PROVA – non cliente»; SAAS_SHIFTS globale resta spento e non si tocca.
    [ "$(basename "$BASE")" = saas-demo ] && { echo "Solo in produzione." >&2; exit 1; }
    OPT=""; [ "$ACTION" = spegni-turni-prova ] && OPT="--togli"
    (cd "$BASE/current" && "$PHP" artisan saas:org:prova-funzione shifts $OPT) || { echo "$ACTION: non riuscita." >&2; exit 1; }
    echo "SAAS_SHIFTS (globale): $(onoff "$(get SAAS_SHIFTS)")"
    echo "$ACTION: eseguita."
    ;;
  gd-webp)
    # Sola lettura: PHP ha GD con WebP (immagini del Sito)? Prova a creare e leggere un'immagine WebP in memoria.
    "$PHP" -r '
      echo "GD: ", extension_loaded("gd") ? "sì" : "NO", PHP_EOL;
      if (! function_exists("gd_info")) { exit(0); }
      $i = gd_info();
      echo "versione GD: ", $i["GD Version"] ?? "?", PHP_EOL;
      echo "WebP: ", ! empty($i["WebP Support"]) ? "sì" : "NO", "; JPEG: ", ! empty($i["JPEG Support"]) ? "sì" : "NO", "; PNG: ", ! empty($i["PNG Support"]) ? "sì" : "NO", "; AVIF: ", ! empty($i["AVIF Support"]) ? "sì" : "no", PHP_EOL;
      if (function_exists("imagewebp")) {
        $im = imagecreatetruecolor(8, 8); ob_start(); $ok = imagewebp($im, null, 80); $b = (string) ob_get_clean();
        $back = $b !== "" && function_exists("imagecreatefromstring") ? @imagecreatefromstring($b) : false;
        echo "prova WebP (scrittura e lettura): ", $ok && $back !== false ? "riuscita" : "NON riuscita", PHP_EOL;
      }
    '
    ;;
  versione-openssl)
    # Sola lettura (revisione Wallet del 3/12/2026, W10/D6): versione di OpenSSL usata da PHP e prova di lettura di un .p12
    # cifrato con gli algoritmi vecchi (RC2/3DES, come li esporta spesso il portachiavi di macOS), creato qui e cancellato.
    # Nessun segreto: chiave e certificato sono di prova, generati al momento.
    "$PHP" -r 'echo "PHP: ", PHP_VERSION, PHP_EOL, "OpenSSL di PHP: ", OPENSSL_VERSION_TEXT, PHP_EOL;'
    command -v openssl >/dev/null 2>&1 && echo "openssl a riga di comando: $(openssl version 2>&1)" || echo "openssl a riga di comando: non c'è"
    T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
    if command -v openssl >/dev/null 2>&1 \
      && openssl req -x509 -newkey rsa:2048 -nodes -keyout "$T/k.pem" -out "$T/c.pem" -days 1 -subj "/CN=prova" >/dev/null 2>&1 \
      && { openssl pkcs12 -export -legacy -inkey "$T/k.pem" -in "$T/c.pem" -out "$T/p.p12" -passout pass:prova >/dev/null 2>&1 \
        || openssl pkcs12 -export -descert -inkey "$T/k.pem" -in "$T/c.pem" -out "$T/p.p12" -passout pass:prova >/dev/null 2>&1; }; then
      P12="$T/p.p12" "$PHP" -r '$ok = openssl_pkcs12_read((string) file_get_contents(getenv("P12")), $c, "prova"); echo "PHP legge un .p12 con algoritmi vecchi: ", $ok ? "sì" : "NO (serve il caricamento PEM)", PHP_EOL;'
    else
      echo "Prova del .p12 vecchio non eseguita (openssl a riga di comando assente o senza -legacy)."
    fi
    ;;
  demo-azzera)
    # Solo demo, su ordine del titolare (1/12/2026): lo stesso azzeramento della notte (saas:demo:reset) lanciato a mano.
    [ "$(basename "$BASE")" = saas-demo ] || { echo "Solo nella demo." >&2; exit 1; }
    (cd "$BASE/current" && "$PHP" artisan saas:demo:reset)
    echo "demo-azzera: eseguita."
    ;;
  *) echo "Azione sconosciuta: $ACTION" >&2; exit 1 ;;
esac
