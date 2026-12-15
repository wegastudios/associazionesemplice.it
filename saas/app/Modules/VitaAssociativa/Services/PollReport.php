<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Documenti\Contracts\Pdf;
use App\Modules\VitaAssociativa\Models\Poll;
use App\Modules\VitaAssociativa\Rules\PollRules;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Risultati di una votazione da scaricare (dal plugin, Docs::poll): verbale in PDF e tabella CSV. Nel voto segreto
 * solo a votazione chiusa: a voto aperto i conteggi parziali, confrontati nel tempo, rivelerebbero le scelte.
 *
 * @phpstan-import-type PollRow from PollService
 */
final readonly class PollReport
{
    private const LEFT = 56.0;

    private const TOP = 64.0;

    private const BOTTOM = 790.0;

    public function __construct(private PollService $polls, private Activities $activities, private OrgContext $context, private DatabaseManager $db) {}

    /** Risultati e nomi non si mostrano: voto segreto non ancora chiuso. */
    public static function hidden(bool $secret, string $status): bool
    {
        return $secret && $status !== PollRules::CLOSED;
    }

    /** @throws InvalidArgumentException */
    public function csv(Poll $poll): string
    {
        $row = $this->visible($poll);
        $results = $this->polls->results($poll->id, true);
        $rows = [];
        foreach ($results['options'] as $o) {
            $rows[] = [$o['label'], $o['count'], $o['percent'].'%', implode(', ', $o['names'])];
        }

        return Csv::build(['Risposta', 'Voti', 'Sul totale dei votanti', $row['secret'] ? 'Chi ha scelto (voto segreto: non registrato)' : 'Chi ha scelto'], $rows);
    }

    /** @throws InvalidArgumentException */
    public function pdf(Poll $poll): string
    {
        $row = $this->visible($poll);
        $results = $this->polls->results($poll->id, true);

        $pdf = new Pdf;
        $y = $this->write($pdf, self::TOP, $this->orgName(), 13, true);
        $y = $this->write($pdf, $y, 'Verbale dei risultati – '.$row['kind_label'], 12, true);
        $y = $this->write($pdf, $y + 8, $row['title'], 12, true);
        if ($row['question'] !== '') {
            $y = $this->write($pdf, $y, $row['question']);
        }

        $audience = 'tutti i soci in regola';
        if ($row['audience'] === PollRules::AUDIENCE_ACTIVITY && $row['activity_id'] !== null) {
            $audience = 'gli iscritti all\'attività «'.($this->activities->names([$row['activity_id']])[$row['activity_id']] ?? '').'»';
        }
        $y = $this->write($pdf, $y + 8, 'Votazione aperta dal '.self::when($row['opens_at']).' al '.self::when($row['closes_at']).'. Hanno diritto al voto: '.$audience.'.');
        $how = $row['secret'] ? 'Voto segreto: si è registrato chi ha votato, non cosa ha scelto. ' : 'Voto palese. ';
        $how .= $row['multiple']
            ? 'Si potevano scegliere più risposte'.($row['max_choices'] > 0 ? ' (al massimo '.$row['max_choices'].')' : '').'.'
            : 'Si sceglieva una sola risposta.';
        $y = $this->write($pdf, $y, $how);
        $y = $this->write($pdf, $y, 'Hanno votato '.$results['voters'].' soci su '.$results['eligible'].' con diritto al voto.');

        $y = $this->write($pdf, $y + 8, 'Risultati', 11, true);
        foreach ($results['options'] as $o) {
            $y = $this->write($pdf, $y, $o['label'].': '.$o['count'].' voti ('.$o['percent'].'%)'.(in_array($o['id'], $results['winners'], true) ? ' – più votata' : ''));
            if ($o['names'] !== []) {
                $y = $this->write($pdf, $y, implode(', ', $o['names']), 9);
            }
        }
        if ($row['status'] !== PollRules::CLOSED) {
            $y = $this->write($pdf, $y + 8, 'Attenzione: la votazione non è ancora chiusa, i risultati sono provvisori.', 9, true);
        }
        $y = $this->write($pdf, $y + 8, 'Documento generato il '.now('Europe/Rome')->format('d/m/Y').'.', 9);

        if ($y > self::BOTTOM - 100) {
            $pdf->addPage();
            $y = self::TOP;
        }
        $y += 56;
        $right = $pdf->width / 2 + 16;
        $pdf->text(self::LEFT, $y, 'Il segretario');
        $pdf->line(self::LEFT, $y + 40, self::LEFT + 190, $y + 40);
        $pdf->text($right, $y, 'Il presidente');
        $pdf->line($right, $y + 40, $right + 190, $y + 40);

        return $pdf->output();
    }

    /**
     * @return PollRow
     *
     * @throws InvalidArgumentException
     */
    private function visible(Poll $poll): array
    {
        $row = $this->polls->row($poll);
        if (self::hidden($row['secret'], $row['status'])) {
            throw new InvalidArgumentException('Nel voto segreto i risultati si scaricano a votazione chiusa.');
        }

        return $row;
    }

    /** «2099-04-10T18:00» in «10/04/2099 18:00». */
    private static function when(string $local): string
    {
        [$d, $h] = array_pad(explode('T', $local, 2), 2, '');

        return implode('/', array_reverse(explode('-', $d))).($h === '' ? '' : ' '.$h);
    }

    private function orgName(): string
    {
        $name = $this->db->connection($this->context->require()->connection)->table('app.orgs')->value('name');

        return is_string($name) ? $name : '';
    }

    private function write(Pdf $pdf, float $y, string $text, float $size = 11, bool $bold = false): float
    {
        foreach (explode("\n", str_replace("\r", '', $text)) as $paragraph) {
            foreach (Pdf::wrap($paragraph, $pdf->width - 2 * self::LEFT, $size, $bold) as $line) {
                if ($y > self::BOTTOM) {
                    $pdf->addPage();
                    $y = self::TOP;
                }
                $pdf->text(self::LEFT, $y, $line, $size, $bold);
                $y += $size * 1.45;
            }
        }

        return $y;
    }
}
