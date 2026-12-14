<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Pdf;
use App\Modules\VitaAssociativa\Models\Minute;
use Illuminate\Database\DatabaseManager;

/** Il verbale da stampare e firmare: intestazione, dati della riunione, testo, spazio per le firme. */
final readonly class MinutePdf
{
    private const LEFT = 56.0;

    private const TOP = 64.0;

    private const BOTTOM = 790.0;

    public function __construct(private OrgContext $context, private DatabaseManager $db) {}

    public function render(Minute $m): string
    {
        $pdf = new Pdf;
        $y = self::TOP;

        $y = $this->write($pdf, $y, $this->orgName(), 13, true);
        $y = $this->write($pdf, $y, 'Verbale n. '.$m->number().' – '.(MinuteService::KINDS[$m->kind] ?? $m->kind), 12, true);
        $y = $this->write($pdf, $y, 'Riunione del '.$m->meeting_date->format('d/m/Y').((string) $m->place === '' ? '' : ' – '.$m->place));
        if ($m->approved_on !== null) {
            $y = $this->write($pdf, $y, 'Approvato il '.$m->approved_on->format('d/m/Y'));
        }
        $y = $this->write($pdf, $y + 8, $m->title, 12, true);
        foreach (['Presenti' => (string) $m->attendees, 'Ordine del giorno' => (string) $m->agenda, 'Verbale' => $m->body] as $label => $text) {
            if ($text !== '') {
                $y = $this->write($pdf, $y + 8, $label, 11, true);
                $y = $this->write($pdf, $y, $text);
            }
        }

        if ($y > self::BOTTOM - 100) {
            $pdf->addPage();
            $y = self::TOP;
        }
        $y += 56;
        $right = $pdf->width / 2 + 16;
        $pdf->text(self::LEFT, $y, 'Il presidente');
        $pdf->line(self::LEFT, $y + 40, self::LEFT + 190, $y + 40);
        $pdf->text($right, $y, 'Il segretario');
        $pdf->line($right, $y + 40, $right + 190, $y + 40);

        return $pdf->output();
    }

    private function orgName(): string
    {
        $name = $this->db->connection($this->context->require()->connection)->table('app.orgs')->value('name');

        return is_string($name) ? $name : '';
    }

    /** Scrive il testo a capo, con le pagine che servono; ritorna la nuova altezza. */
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
