<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Rules\AttestatoRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Documenti\Contracts\Pdf;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Attestato di partecipazione in PDF (dal Pro 1.3.29 del plugin): intestazione dell'ente, numero progressivo dell'anno,
 * testo con i segnaposto, firme (presidente e/o responsabile) e riga in fondo. Le ore si scrivono solo se tutti gli
 * incontri a cui la persona ha partecipato hanno l'orario (date di eventi); per i corsi senza orari il testo non le ha.
 */
final readonly class AttestatoPdf
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private AttendanceService $attendance,
        private AttestatoService $attestati,
    ) {}

    /**
     * @return array{pdf: string, activity: string, filename: string}
     *
     * @throws InvalidArgumentException
     */
    public function build(string $attestatoId): array
    {
        $r = Str::isUuid($attestatoId) ? $this->connection()->table('app.attestati')->where('id', $attestatoId)->first() : null;
        if ($r === null) {
            throw new InvalidArgumentException('Attestato non trovato.');
        }
        $activityId = self::str($r->activity_id);
        $personId = self::str($r->person_id);
        $from = substr(self::str($r->period_from), 0, 10);
        $to = substr(self::str($r->period_to), 0, 10);
        $year = is_numeric($r->year) ? (int) $r->year : 0;
        $numero = is_numeric($r->numero) ? (int) $r->numero : 0;

        $activity = $this->connection()->table('app.activities')->where('id', $activityId)->value('name');
        $person = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);
        $orgName = $this->connection()->table('app.orgs')->value('name');
        $settings = $this->attestati->settings($activityId);

        $summary = $this->attendance->summary($activityId, $from, $to);
        $presenze = 0;
        $totale = 0;
        $byDate = [];
        foreach ($summary['people'] as $p) {
            if ($p['id'] === $personId) {
                $presenze = $p['present'];
                $totale = $p['total'];
                $byDate = $p['by_date'];
            }
        }
        $minutes = $this->minutes($activityId, $byDate);
        $template = $settings['custom_text'] !== '' ? $settings['custom_text'] : (is_string($t = $this->settings->get('attestati.text')) && trim($t) !== '' ? $t : AttestatoRules::DEFAULT_TEXT);
        $footer = is_string($f = $this->settings->get('attestati.footer')) ? $f : AttestatoRules::DEFAULT_FOOTER;
        $first = self::str($person->first_name ?? '');
        $last = self::str($person->last_name ?? '');
        $body = AttestatoRules::render($template, [
            'nome' => $first, 'cognome' => $last, 'attivita' => self::str($activity), 'dal' => $from, 'al' => $to,
            'presenze' => $presenze, 'totale' => $totale, 'minuti' => $minutes, 'associazione' => self::str($orgName),
        ]);

        $signers = [];
        foreach (AttestatoRules::signerRoles($settings['signers']) as $role) {
            if ($role === 'president') {
                $name = is_string($n = $this->settings->get('ente.legal_rep')) ? trim($n) : '';
                $signers[] = ['role' => 'Il presidente', 'name' => $name];
            } else {
                $signers[] = ['role' => 'Il responsabile', 'name' => $settings['signer_person_id'] !== '' ? (string) $this->attestati->personName($settings['signer_person_id']) : ''];
            }
        }

        $pdf = new Pdf;
        $w = $pdf->width;
        $pdf->text(50, 62, self::str($orgName) !== '' ? self::str($orgName) : 'Associazione', 17, true);
        $pdf->line(50, 74, $w - 50, 74, 1.2);
        $pdf->text($w / 2, 140, 'ATTESTATO DI PARTECIPAZIONE', 18, true, 'C');
        $pdf->text($w / 2, 162, 'N. '.$numero.'/'.$year, 11, false, 'C');
        $y = 220.0;
        foreach (Pdf::wrap($body, $w - 120, 13) as $line) {
            $pdf->text(60, $y, $line, 13);
            $y += 20;
        }
        $y = max($y + 50, 520.0);
        $count = count($signers);
        foreach ($signers as $i => $s) {
            $x = $count === 1 ? $w - 200 : ($i === 0 ? 150 : $w - 150);
            $pdf->text($x, $y, $s['role'], 10, false, 'C');
            $pdf->line($x - 70, $y + 40, $x + 70, $y + 40);
            if ($s['name'] !== '') {
                $pdf->text($x, $y + 54, $s['name'], 10, false, 'C');
            }
        }
        $pdf->text(60, 700, 'Rilasciato il '.AttestatoRules::itDate(substr(self::str($r->issued_on), 0, 10)), 10);
        $y = 780.0;
        foreach (Pdf::wrap($footer, $w - 120, 8) as $line) {
            $pdf->text($w / 2, $y, $line, 8, false, 'C');
            $y += 11;
        }
        $who = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($last)));

        return ['pdf' => $pdf->output(), 'activity' => self::str($activity), 'filename' => 'attestato-'.$numero.'-'.$year.'-'.($who !== '' ? $who : 'persona').'.pdf'];
    }

    /**
     * Minuti totali delle date a cui la persona era presente, se tutte hanno l'orario (solo attività a date).
     *
     * @param  array<string, bool>  $byDate
     */
    private function minutes(string $activityId, array $byDate): ?int
    {
        $dates = array_keys(array_filter($byDate));
        if ($dates === []) {
            return null;
        }
        /** @var array<string, int|null> $byDay */
        $byDay = [];
        $rows = $this->connection()->table('app.activity_sessions')->where('activity_id', $activityId)->whereNull('cancelled_at')
            ->whereIn('session_date', $dates)->get(['session_date', 'start_time', 'end_time']);
        foreach ($rows as $s) {
            $m = AttestatoRules::minutesBetween(is_string($s->start_time) ? $s->start_time : null, is_string($s->end_time) ? $s->end_time : null);
            $d = substr(self::str($s->session_date), 0, 10);
            $known = ! array_key_exists($d, $byDay) || $byDay[$d] !== null;
            $byDay[$d] = $m === null || ! $known ? null : ($byDay[$d] ?? 0) + $m;
        }
        $dateMinutes = [];
        foreach ($dates as $d) {
            $dateMinutes[$d] = $byDay[$d] ?? null;
        }

        return AttestatoRules::sumMinutes($byDate, $dateMinutes);
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
