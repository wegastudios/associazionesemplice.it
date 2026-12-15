<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Documenti\Contracts\Pdf;
use App\Modules\Documenti\Contracts\QrCode;

/**
 * La tessera da stampare (dal plugin): un riquadro di 85,6 × 54 mm, come una carta, su un foglio A4, con il nome
 * dell'associazione, i dati del socio e il codice QR. Si ritaglia lungo il bordo.
 */
final class CardPdf
{
    private const MM = 2.8346;

    /** Base su altezza dello spazio sotto la fascia: l'immagine di sfondo si ritaglia su questa. */
    public const BACKGROUND_RATIO = (85.6 * self::MM) / (54 * self::MM - 38);

    /**
     * @param  array{first_name: string, last_name: string, type_label: string, card_number: string|null, year: string, valid_to: string|null, ...}  $card
     */
    public function render(string $orgName, array $card, string $verifyUrl, string $color = CardDesign::DEFAULT_COLOR, ?string $logo = null, ?string $background = null): string
    {
        $pdf = new Pdf;
        $w = 85.6 * self::MM;
        $h = 54 * self::MM;
        $x = ($pdf->width - $w) / 2;
        $y = 60.0;

        if ($background !== null) {
            $pdf->image($background, $x, $y + 38, $w, $h - 38);
        }
        $pdf->fillRect($x, $y, $w, 38, $color);
        $pdf->color('#ffffff');
        $start = 10.0;
        $size = $logo === null ? false : @getimagesizefromstring($logo);
        if ($logo !== null && $size !== false) {
            $lw = min(60.0, 28 * $size[0] / $size[1]);
            $lh = $lw * $size[1] / $size[0];
            $pdf->image($logo, $x + 8, $y + (38 - $lh) / 2, $lw, $lh);
            $start = 8 + $lw + 8;
        }
        $pdf->text($x + $start, $y + 23, Pdf::fit($orgName, $w - $start - 10, 11, true), 11, true);
        $pdf->color();

        $qr = 72.0;
        $qx = $x + $w - $qr - 8;
        $qy = $y + 46;
        $matrix = QrCode::matrix($verifyUrl);
        $cell = $qr / count($matrix);
        $pdf->fillRect($qx - 4, $qy - 4, $qr + 8, $qr + 8, '#ffffff');
        foreach ($matrix as $r => $row) {
            foreach ($row as $c => $dark) {
                if ($dark) {
                    // Un filo di sovrapposizione: senza, alcuni lettori vedono righe bianche tra i moduli.
                    $pdf->fillRect($qx + $c * $cell, $qy + $r * $cell, $cell + 0.05, $cell + 0.05, '#000000');
                }
            }
        }

        $left = $w - $qr - 26;
        $line = $y + 60;
        foreach (Pdf::wrap(trim($card['first_name'].' '.$card['last_name']), $left, 12, true) as $part) {
            $pdf->text($x + 10, $line, Pdf::fit($part, $left, 12, true), 12, true);
            $line += 15;
        }
        $line += 2;
        // Testi personalizzati dell'associazione (OrgTexts): tipo di socio e diciture, mai il nome o il numero.
        foreach ([OrgTexts::say($card['type_label']), $card['card_number'] === null || $card['card_number'] === '' ? '' : OrgTexts::say('Tessera n. {numero}', ['numero' => $card['card_number']]),
            OrgTexts::say('Anno {anno}', ['anno' => $card['year']]), $card['valid_to'] === null ? '' : OrgTexts::say('Valida fino al {data}', ['data' => $card['valid_to']])] as $text) {
            if ($text !== '') {
                $pdf->text($x + 10, $line, Pdf::fit($text, $left, 8), 8);
                $line += 11;
            }
        }

        foreach ([[$x, $y, $x + $w, $y], [$x, $y + $h, $x + $w, $y + $h], [$x, $y, $x, $y + $h], [$x + $w, $y, $x + $w, $y + $h]] as [$x1, $y1, $x2, $y2]) {
            $pdf->line($x1, $y1, $x2, $y2, 0.5);
        }
        $pdf->text($pdf->width / 2, $y + $h + 24, Pdf::fit(OrgTexts::say('Ritaglia lungo il bordo. Il codice QR dice se la tessera è valida nel momento in cui lo si legge.'), $pdf->width - 40, 9), 9, false, 'C');

        return $pdf->output();
    }
}
