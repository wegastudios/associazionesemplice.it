<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Export;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\VitaAssociativa\Services\AssemblyService;
use App\Modules\VitaAssociativa\Services\MinuteService;
use App\Modules\VitaAssociativa\Services\PollService;

/**
 * Vita associativa nell'esportazione completa («cliente che va via»): libro dei verbali con il testo intero, assemblee con
 * presenze e deleghe, votazioni con i risultati e, nel voto palese, chi ha scelto cosa. Nel voto segreto solo chi ha
 * votato, mai cosa. Le persone anonimizzate compaiono come «Persona anonimizzata».
 */
final readonly class VitaAssociativaDataExport implements DataExport
{
    public function __construct(private MinuteService $minutes, private AssemblyService $assemblies, private PollService $polls) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        $files = [];

        $rows = [];
        foreach ($this->minutes->all() as $m) {
            $rows[] = [$m['number'], $m['kind_label'], $m['meeting_date'], $m['place'], $m['title'], $m['attendees'], $m['agenda'], $m['body'], $m['approved_on'] ?? ''];
        }
        if ($rows !== []) {
            $files['vita-associativa/verbali.csv'] = Csv::build(['Numero', 'Tipo', 'Data', 'Luogo', 'Titolo', 'Presenti', 'Ordine del giorno', 'Testo', 'Approvato il'], $rows);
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
