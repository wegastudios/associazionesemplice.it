#!/usr/bin/env bash
# Minuti di GitHub Actions, contati come li fattura GitHub per i repository privati: ogni job arrotondato al minuto intero, tentativi ripetuti
# e job annullati compresi; quelli saltati non contano. I job Windows sono riportati in «minuti Linux» (0,010 $ contro 0,006 $ al minuto).
# Finché il repository è pubblico GitHub non li addebita: questo è il consumo che avremmo da privato.
#
# Uso: bash .github/scripts/minuti-ci.sh DAL [AL] [file-storico.tsv]      date AAAA-MM-GG, oppure istante UTC AAAA-MM-GGTHH:MM:SSZ per DAL
#   Con il file storico aggiunge o sostituisce le esecuzioni del periodo e fa il resoconto di tutto il file.
# Servono gh (con accesso al repository) e awk.
set -euo pipefail
DAL="${1:?Uso: minuti-ci.sh DAL [AL] [storico.tsv]}"; AL="${2:-$(date -u +%F)}"; STORICO="${3:-}"
REPO="${GITHUB_REPOSITORY:-$(gh repo view --json nameWithOwner --jq .nameWithOwner)}"
INCLUSI="${MINUTI_INCLUSI:-2000}"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT

# Un giorno alla volta: GitHub non elenca più di 1.000 esecuzioni per ricerca.
g="${DAL:0:10}"
while [[ ! "$g" > "${AL:0:10}" ]]; do
	q="$g..$g"; [ "$g" = "${DAL:0:10}" ] && [ ${#DAL} -gt 10 ] && q="$DAL..${g}T23:59:59Z"
	gh api --paginate "repos/$REPO/actions/runs?per_page=100&created=$q" --jq '.workflow_runs[] | [.id, .created_at, .name, .event, .head_branch, .status] | @tsv' >> "$tmp/run.tsv"
	g="$(date -u -d "$g + 1 day" +%F)"
done
sort -u "$tmp/run.tsv" -o "$tmp/run.tsv"
aperte="$(awk -F'\t' '$6 != "completed"' "$tmp/run.tsv" | wc -l)"

# Un file per esecuzione: se una richiesta non riesce ci si ferma, un conteggio parziale sarebbe sbagliato.
mkdir "$tmp/job"
export REPO tmp
job() {
	gh api --paginate "repos/$REPO/actions/runs/$1/jobs?per_page=100&filter=all" --jq '.jobs[] | select(.status == "completed" and .conclusion != "skipped" and (.runner_id // 0) > 0)
		| ((.completed_at | fromdate) - (.started_at | fromdate)) as $s
		| [.run_id, .id, .name, $s, ([($s / 60 | ceil), 1] | max), (if (.labels | join(" ") | test("windows"; "i")) then 1.6667 else 1 end)] | @tsv' > "$tmp/job/$1"
}
export -f job
awk -F'\t' '$6 == "completed" {print $1}' "$tmp/run.tsv" | xargs -r -P 6 -I{} bash -c 'job {}' || { echo "Conteggio incompleto: una richiesta a GitHub non è riuscita. Riprova più tardi." >&2; exit 1; }

# Colonne: esecuzione, creata, flusso, evento, ramo, job, nome del job, secondi, minuti fatturabili, peso
find "$tmp/job" -type f -exec cat {} + > "$tmp/job.tsv"
awk -F'\t' -v OFS='\t' 'NR == FNR {r[$1] = $2 OFS $3 OFS $4 OFS $5; next} $1 in r {print $1, r[$1], $2, $3, $4, $5, $6}' "$tmp/run.tsv" "$tmp/job.tsv" | sort > "$tmp/nuovi.tsv"
if [ -n "$STORICO" ]; then
	touch "$STORICO"
	awk -F'\t' 'NR == FNR {via[$1] = 1; next} !($1 in via)' "$tmp/run.tsv" "$STORICO" | cat - "$tmp/nuovi.tsv" | sort > "$tmp/storico.tsv"
	cp "$tmp/storico.tsv" "$STORICO"; dati="$STORICO"
else dati="$tmp/nuovi.tsv"; fi

[ -s "$dati" ] || { echo "Nessuna esecuzione nel periodo."; exit 0; }
[ "$aperte" = 0 ] || echo "Attenzione: $aperte esecuzioni ancora in corso, non contate."
LC_ALL=C awk -F'\t' -v inclusi="$INCLUSI" '
	{ m = $9 * $10; w[$3] += m; tot += m; sec += $8; gg[substr($2, 1, 10)] += m
	  if (!(($1) in visto)) { visto[$1] = 1; n[$3]++; nt++; ng[substr($2, 1, 10)]++ } }
	END {
		print "| Flusso | Esecuzioni | Minuti | Minuti per esecuzione |\n|---|---:|---:|---:|"
		ord = "sort -t\"|\" -k4,4nr"
		for (k in w) printf "| %s | %d | %.0f | %.1f |\n", k, n[k], w[k], w[k] / n[k] | ord
		close(ord)
		printf "| **Totale** | **%d** | **%.0f** | %.1f |\n\n", nt, tot, tot / nt
		print "| Giorno (UTC) | Esecuzioni | Minuti |\n|---|---:|---:|"
		ord = "sort"
		for (k in gg) { printf "| %s | %d | %.0f |\n", k, ng[k], gg[k] | ord }
		close(ord)
		printf "\nDurata effettiva %.0f minuti, %.0f con l’arrotondamento di GitHub. Inclusi nel piano: %d al mese per tutto l’account.\n", sec / 60, tot, inclusi
	}' "$dati"
