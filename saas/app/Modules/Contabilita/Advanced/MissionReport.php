<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Relazione di missione (Mod. C del D.M. 5/3/2020, modelli di bilancio degli ETS; titolare 9/12/2026: «modello da
 * compilare»). Un testo per ogni punto del modello e per anno fiscale; i numeri restano nel Mod. A e B della partita
 * doppia, a cui i suggerimenti rimandano. Con l'anno chiuso non si cambia. Titoli e ordine dei punti DA FAR CONTROLLARE
 * AI CONSULENTI.
 */
final readonly class MissionReport
{
    /** Punto => [titolo, suggerimento]. */
    public const SECTIONS = [
        'generali' => ['1. Informazioni generali sull\'ente', 'Missione, attività di interesse generale svolte, sezione del RUNTS, regime fiscale, sedi e luoghi delle attività.'],
        'associati' => ['2. Associati e loro partecipazione alla vita dell\'ente', 'Numero degli associati, attività svolte nei loro confronti, partecipazione alle assemblee.'],
        'criteri' => ['3. Criteri di valutazione', 'Criteri applicati nella valutazione delle voci del bilancio e nelle rettifiche di valore.'],
        'immobilizzazioni' => ['4. Movimenti delle immobilizzazioni', 'Costo, ammortamenti, acquisti, dismissioni dell\'anno: vedi il registro dei beni nella partita doppia.'],
        'impianto' => ['5. Costi di impianto, di ampliamento e di sviluppo', 'Composizione e motivi dell\'iscrizione, se presenti.'],
        'crediti_debiti' => ['6. Crediti e debiti oltre cinque anni', 'Crediti e debiti con durata residua oltre cinque anni e debiti con garanzie reali.'],
        'ratei_fondi' => ['7. Ratei, risconti e altri fondi', 'Composizione delle voci «ratei e risconti» e «altri fondi».'],
        'patrimonio' => ['8. Patrimonio netto', 'Movimenti delle voci del patrimonio netto, origine, possibilità di utilizzo e destinazione.'],
        'impegni' => ['9. Impegni su fondi con finalità specifiche', 'Impegni di spesa o di reinvestimento di fondi o contributi ricevuti per una finalità: vedi Fondi.'],
        'liberali_condizionate' => ['10. Debiti per erogazioni liberali condizionate', 'Erogazioni ricevute con una condizione non ancora avverata.'],
        'rendiconto' => ['11. Analisi del rendiconto gestionale', 'Principali componenti del rendiconto gestionale, per area di attività.'],
        'erogazioni' => ['12. Erogazioni liberali ricevute', 'Erogazioni liberali dell\'anno, anche in natura (beni ricevuti in dono).'],
        'personale' => ['13. Dipendenti e volontari', 'Numero medio dei dipendenti per categoria e dei volontari iscritti nel registro che operano in modo non occasionale.'],
        'compensi' => ['14. Compensi agli organi', 'Compensi all\'organo esecutivo, all\'organo di controllo e a chi fa la revisione legale.'],
        'patrimoni_destinati' => ['15. Patrimoni destinati a uno specifico affare', 'Elementi patrimoniali, finanziari ed economici, se presenti.'],
        'parti_correlate' => ['16. Operazioni con parti correlate', 'Operazioni con parti correlate non concluse a condizioni di mercato.'],
        'avanzo' => ['17. Destinazione dell\'avanzo o copertura del disavanzo', 'Proposta all\'assemblea: vedi il risultato nel Mod. B.'],
        'andamento' => ['18. Situazione dell\'ente e andamento della gestione', 'Andamento dell\'anno, risorse e loro impiego.'],
        'evoluzione' => ['19. Evoluzione prevedibile della gestione', 'Previsioni e mantenimento degli equilibri economici e finanziari.'],
        'finalita' => ['20. Modalità di perseguimento delle finalità statutarie', 'Come le attività dell\'anno hanno perseguito le finalità dello statuto.'],
        'attivita_diverse' => ['21. Contributo delle attività diverse', 'Contributo alla missione e carattere secondario e strumentale delle attività diverse.'],
        'figurativi' => ['22. Costi e proventi figurativi', 'Prospetto dei costi e proventi figurativi, se indicati in calce al rendiconto.'],
        'retribuzioni' => ['23. Differenza retributiva tra dipendenti', 'Rapporto tra la retribuzione annua lorda massima e minima dei dipendenti.'],
        'raccolta_fondi' => ['24. Raccolte fondi', 'Descrizione delle raccolte pubbliche di fondi dell\'anno e del loro rendiconto.'],
    ];

    public const MAX_LENGTH = 20000;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
        private AddOns $features,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::MissionReport);
    }

    /** @return array<string, string> punto => testo (vuoto se non scritto) */
    public function texts(int $year): array
    {
        $out = array_fill_keys(array_keys(self::SECTIONS), '');
        foreach ($this->connection()->table('app.mission_reports')->where('year', $year)->get(['section', 'body']) as $r) {
            if (is_string($r->section ?? null) && is_string($r->body ?? null) && array_key_exists($r->section, $out)) {
                $out[$r->section] = $r->body;
            }
        }

        return $out;
    }

    public function closed(int $year): bool
    {
        return $this->connection()->table('app.fiscal_years')->where('year', $year)->where('status', 'closed')->exists();
    }

    /**
     * Salva i testi dei punti dati; un testo vuoto toglie il punto.
     *
     * @param  array<string, string>  $texts
     *
     * @throws LedgerError
     */
    public function save(int $year, array $texts): void
    {
        if ($this->closed($year)) {
            throw new LedgerError('L\'anno fiscale '.$year.' è chiuso: la relazione di missione non si cambia.');
        }
        $c = $this->connection();
        $org = $this->context->require()->id;
        $by = $this->auth->guard()->id();
        $changed = 0;
        $c->transaction(function () use ($c, $org, $by, $year, $texts, &$changed): void {
            foreach ($texts as $section => $body) {
                if (! array_key_exists($section, self::SECTIONS)) {
                    continue;
                }
                $body = trim($body);
                if (mb_strlen($body) > self::MAX_LENGTH) {
                    throw new LedgerError('Il punto «'.self::SECTIONS[$section][0].'» è troppo lungo.');
                }
                if ($body === '') {
                    $changed += $c->table('app.mission_reports')->where('year', $year)->where('section', $section)->delete();

                    continue;
                }
                $c->table('app.mission_reports')->upsert(
                    [['org_id' => $org, 'year' => $year, 'section' => $section, 'body' => $body, 'updated_by' => is_string($by) ? $by : null, 'updated_at' => now()]],
                    ['org_id', 'year', 'section'],
                    ['body', 'updated_by', 'updated_at'],
                );
                $changed++;
            }
            $this->audit->record('mission_report.saved', 'app.mission_reports', null, ['year' => $year, 'sections' => $changed]);
        });
    }

    /** @return list<int> gli anni fiscali, dal più recente */
    public function years(): array
    {
        $years = [];
        foreach ($this->connection()->table('app.fiscal_years')->orderByDesc('year')->pluck('year') as $y) {
            if (is_numeric($y)) {
                $years[] = (int) $y;
            }
        }

        return $years;
    }

    public function count(): int
    {
        return $this->connection()->table('app.mission_reports')->count();
    }

    public function purge(): int
    {
        return $this->connection()->table('app.mission_reports')->delete();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
