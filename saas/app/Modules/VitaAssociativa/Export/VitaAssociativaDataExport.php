<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Export;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\VitaAssociativa\Services\AssemblyService;
use App\Modules\VitaAssociativa\Services\ConventionService;
use App\Modules\VitaAssociativa\Services\DocumentService;
use App\Modules\VitaAssociativa\Services\InventoryService;
use App\Modules\VitaAssociativa\Services\MinuteService;
use App\Modules\VitaAssociativa\Services\PollService;

/**
 * Vita associativa nell'esportazione completa («cliente che va via»): libro dei verbali con il testo intero, assemblee con
 * presenze e deleghe, votazioni con i risultati e, nel voto palese, chi ha scelto cosa. Nel voto segreto solo chi ha
 * votato, mai cosa. Le persone anonimizzate compaiono come «Persona anonimizzata».
 */
final readonly class VitaAssociativaDataExport implements DataExport
{
    public function __construct(private MinuteService $minutes, private AssemblyService $assemblies, private PollService $polls, private InventoryService $inventory, private ConventionService $conventions, private DocumentService $documents) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        $files = [];

        $rows = [];
        foreach ($this->minutes->all() as $m) {
            $rows[] = [$m['number'], $m['kind_label'], $m['meeting_date'], $m['place'], $m['title'], $m['attendees'], $m['agenda'], $m['body'], $m['approved_on'] ?? '', $m['signed_label'], $m['signed_name'], $m['signed_sha256']];
        }
        if ($rows !== []) {
            $files['vita-associativa/verbali.csv'] = Csv::build(['Numero', 'Tipo', 'Data', 'Luogo', 'Titolo', 'Presenti', 'Ordine del giorno', 'Testo', 'Approvato il', 'Firma', 'File firmato', 'Impronta SHA-256'], $rows);
        }

        $list = [];
        $attendance = [];
        foreach ($this->assemblies->all() as $a) {
            $t = $this->assemblies->tally($a['id']);
            $list[] = [
                $a['title'], $a['kind_label'], self::when($a['first_call_at']), self::when($a['second_call_at']), $a['place'], $a['status_label'],
                $a['convened_on'] ?? '', $a['call_held'] === 0 ? '' : (string) $a['call_held'], (string) $t['eligible'],
                (string) $t['present'], (string) $t['proxies'], $a['agenda'],
            ];
            foreach ($this->assemblies->presentPeople($a['id']) as $p) {
                $attendance[] = [$a['title'], self::when($a['first_call_at']), $p['name'], 'Presente', ''];
            }
            foreach ($this->assemblies->proxies($a['id']) as $x) {
                $attendance[] = [$a['title'], self::when($a['first_call_at']), $x['delegator'], 'Delega', $x['delegate']];
            }
        }
        if ($list !== []) {
            $files['vita-associativa/assemblee.csv'] = Csv::build(['Titolo', 'Tipo', 'Prima convocazione', 'Seconda convocazione', 'Luogo', 'Stato', 'Convocata il', 'Convocazione tenuta', 'Aventi diritto', 'Presenti', 'Per delega', 'Ordine del giorno'], $list);
        }
        if ($attendance !== []) {
            $files['vita-associativa/presenze-e-deleghe.csv'] = Csv::build(['Assemblea', 'Prima convocazione', 'Persona', 'Come', 'Delegato a'], $attendance);
        }

        $results = [];
        $voters = [];
        $open = [];
        foreach ($this->polls->all() as $p) {
            $r = $this->polls->results($p['id'], true);
            foreach ($r['options'] as $o) {
                $results[] = [$p['title'], $p['kind_label'], self::when($p['opens_at']), self::when($p['closes_at']), $p['secret'] ? 'Sì' : 'No', $o['label'], (string) $o['count'], $o['percent'].'%', (string) $r['voters']];
                foreach ($o['names'] as $name) {
                    $open[] = [$p['title'], $o['label'], $name];
                }
            }
            foreach ($this->polls->voterNames($p['id']) as $name) {
                $voters[] = [$p['title'], $name];
            }
        }
        if ($results !== []) {
            $files['vita-associativa/votazioni.csv'] = Csv::build(['Titolo', 'Tipo', 'Si apre', 'Si chiude', 'Voto segreto', 'Risposta', 'Voti', 'Percentuale', 'Hanno votato'], $results);
        }
        if ($voters !== []) {
            $files['vita-associativa/votazioni-chi-ha-votato.csv'] = Csv::build(['Votazione', 'Persona'], $voters);
        }
        if ($open !== []) {
            $files['vita-associativa/votazioni-voti-palesi.csv'] = Csv::build(['Votazione', 'Risposta', 'Persona'], $open);
        }

        $items = [];
        foreach ($this->inventory->items() as $i) {
            $items[] = [$i['code'], $i['name'], $i['category'], $i['quantity'], $i['out'], $i['state_label'], $i['location'], $i['value'], $i['purchased_on'], $i['notes']];
        }
        if ($items !== []) {
            $files['vita-associativa/inventario.csv'] = Csv::build(['Codice', 'Nome', 'Categoria', 'Quantità', 'In prestito', 'Stato', 'Ubicazione', 'Valore', 'Acquistato il', 'Note'], $items);
        }
        $loans = [];
        foreach ($this->inventory->loans() as $l) {
            $loans[] = [$l['item_name'], $l['item_code'], $l['person_name'], $l['quantity'], $l['lent_on'], $l['due_on'], $l['returned_on'], $l['status_label'], $l['notes_out'], $l['notes_in']];
        }
        if ($loans !== []) {
            $files['vita-associativa/prestiti.csv'] = Csv::build(['Bene', 'Codice', 'Persona', 'Pezzi', 'Uscita', 'Rientro previsto', 'Rientrato il', 'Situazione', 'Note all\'uscita', 'Note al rientro'], $loans);
        }

        $conv = [];
        foreach ($this->conventions->all() as $c) {
            $conv[] = [$c['name'], $c['category'], $c['benefit'], $c['terms'], $c['valid_from'], $c['valid_to'], $c['status_label'], $c['address'], $c['phone'], $c['email'], $c['website'], $c['code']];
        }
        if ($conv !== []) {
            $files['vita-associativa/convenzioni.csv'] = Csv::build(['Nome', 'Categoria', 'Vantaggio', 'Condizioni', 'Dal', 'Al', 'Situazione', 'Indirizzo', 'Telefono', 'Email', 'Sito', 'Codice'], $conv);
        }

        $docs = [];
        foreach ($this->documents->all() as $d) {
            $docs[] = [$d['title'], $d['category'], $d['doc_date'], $d['visibility_label'], $d['description'], $d['file_name'], $d['size']];
        }
        if ($docs !== []) {
            // L'elenco, non i file: quelli sono cifrati e si scaricano uno per uno dall'archivio.
            $files['vita-associativa/documenti.csv'] = Csv::build(['Titolo', 'Categoria', 'Data', 'Chi lo vede', 'Descrizione', 'File', 'Dimensione'], $docs);
        }

        return $files;
    }

    /** «2099-04-10T18:00» in «10/04/2099 18:00»; vuoto resta vuoto. */
    private static function when(string $local): string
    {
        if ($local === '') {
            return '';
        }
        [$d, $h] = array_pad(explode('T', $local, 2), 2, '');

        return implode('/', array_reverse(explode('-', $d))).($h === '' ? '' : ' '.$h);
    }
}
