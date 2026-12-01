<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

/**
 * Verifiche di fine anno fiscale (dal plugin, YearEndCheck, passo E9c): dal mese che precede l'ultimo mese dell'anno
 * (impostazione `watch_yearend_lead_months`) un avviso fisso elenca le discrepanze da correggere prima della chiusura;
 * nei mesi prima (`watch_yearend_notice_months`) un preavviso. Facoltativo, spento di partenza: un promemoria email
 * (`watch_yearend_email`) all'inizio del preavviso e all'inizio dell'avviso fisso, alla segreteria. Il disavanzo da
 * confermare alla chiusura (anch'esso in YearEndCheck nel plugin) non è dei fondi e resta fuori.
 */
final readonly class YearEndCheck
{
    private const MAIL_MARK = 'contabilita.watch_yearend_mail';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ExpenseFundService $expenses,
        private Discrepancies $discrepancies,
        private WatchSettings $settings,
        private OrgSettings $orgSettings,
        private OrgContacts $contacts,
        private AuditLog $audit,
    ) {}

    /** L'anno fiscale che contiene la data, o null. */
    public function yearOf(string $date): ?int
    {
        $y = $this->connection()->table('app.fiscal_years')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->value('year');

        return is_numeric($y) ? (int) $y : null;
    }

    /** @return array{year: int, start: string, end: string, notice_start: string, phase: string}|null */
    public function window(?string $today = null): ?array
    {
        $today ??= now('Europe/Rome')->toDateString();
        $r = $this->connection()->table('app.fiscal_years')->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->first(['year', 'starts_on', 'ends_on']);
        if ($r === null) {
            return null;
        }
        $v = Row::of($r);

        return ['year' => Row::int($v, 'year')] + FundWatchRules::yearEndWindow($today, substr(Row::text($v, 'starts_on'), 0, 10), substr(Row::text($v, 'ends_on'), 0, 10),
            $this->settings->get('watch_yearend_lead_months'), $this->settings->get('watch_yearend_notice_months'));
    }

    /**
     * L'avviso da mostrare oggi: fase e discrepanze per tipo; null fuori dalla finestra o senza discrepanze (niente
     * messaggi «tutto a posto»).
     *
     * @return array{phase: string, end: string, year: int, items: list<array{label: string, count: int, url: string}>}|null
     */
    public function notice(?string $today = null): ?array
    {
        if (! $this->expenses->enabled()) {
            return null;
        }
        $w = $this->window($today);
        if ($w === null || $w['phase'] === '') {
            return null;
        }
        $items = $this->discrepancies->grouped($w['year']);

        return $items === [] ? null : ['phase' => $w['phase'], 'end' => $w['end'], 'year' => $w['year'], 'items' => $items];
    }

    /** Lavoro giornaliero: una email all'inizio del preavviso e una all'inizio dell'avviso fisso, se ci sono discrepanze. @return int email mandate */
    public function mailJob(?string $today = null): int
    {
        if (! $this->expenses->enabled() || ! $this->settings->on('watch_yearend_email')) {
            return 0;
        }
        $n = $this->notice($today);
        if ($n === null) {
            return 0; // niente da segnalare: si riprova nei giorni seguenti
        }
        $mark = $n['year'].':'.$n['phase'];
        $to = $this->contacts->email();
        if ($to === null || $this->orgSettings->get(self::MAIL_MARK) === $mark) {
            return 0;
        }
        $this->orgSettings->set(self::MAIL_MARK, $mark);
        $lines = array_map(static fn (array $i): string => '- '.$i['count'].' '.$i['label'].': '.url($i['url']), $n['items']);
        $end = substr($n['end'], 8, 2).'/'.substr($n['end'], 5, 2).'/'.substr($n['end'], 0, 4);
        $body = "Ciao,\n\nl'anno fiscale finisce il ".$end.". Conviene sistemare ora queste discrepanze, così non restano correzioni da fare dopo la chiusura:\n\n".implode("\n", $lines);
        Mail::raw($body, static function (Message $m) use ($to): void {
            $m->to($to)->subject('Verifiche di fine anno fiscale');
        });
        $this->audit->record('fund_watch.yearend_mail', 'app.settings', null, ['phase' => $n['phase'], 'year' => $n['year']]);

        return 1;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
