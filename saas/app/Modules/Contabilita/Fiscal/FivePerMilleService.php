<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\FivePerMilleRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * 5 per mille (add-on Fiscale, dal plugin FivePerMille): il messaggio per chiedere la firma ai soci e il registro dei
 * contributi ricevuti, con le scadenze del rendiconto sull'utilizzo, della trasmissione e della pubblicazione. Le regole
 * e le fonti di legge stanno in {@see FivePerMilleRules}. Un contributo rendicontato non si cancella: il rendiconto si
 * conserva 10 anni.
 *
 * @phpstan-type Contribution array{id: string, tax_year: int, amount_cents: int, choices: int, received_on: string, reported_on: string|null, report_notes: string|null, sent_on: string|null, published_on: string|null, published_url: string|null}
 */
final readonly class FivePerMilleService
{
    public const TEXT_KEY = 'five_per_mille.text';

    /**
     * Promemoria delle scadenze in Bacheca: accesi di partenza per chi ha l'add-on, l'ente li spegne (decisione del
     * titolare, 3/12/2026). Si salva solo lo spento ('off'); vuoto = acceso.
     */
    public const REMINDERS_KEY = 'five_per_mille.reminders';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
        private OrgSettings $settings,
        private AddOns $features,
        private FiscalRules $rules,
    ) {}

    /**
     * Le scadenze e gli obblighi di un contributo, con le regole fiscali in vigore il giorno dell'accredito.
     *
     * @param  Contribution  $r
     * @return array{due: string, send_by: string, publish_by: string, must_send: bool, must_publish: bool, status_months: int}
     */
    public function terms(array $r): array
    {
        $on = $r['received_on'];
        $months = $this->rules->int(ContabilitaFiscalRules::FPM_REPORT_MONTHS, $on);
        $send = $this->rules->int(ContabilitaFiscalRules::FPM_SEND_DAYS, $on);

        return [
            'due' => FivePerMilleRules::dueDate($on, $months),
            'send_by' => FivePerMilleRules::sendDate($on, $months, $send),
            'publish_by' => FivePerMilleRules::publishDate($on, $months, $send, $this->rules->int(ContabilitaFiscalRules::FPM_PUBLISH_DAYS, $on)),
            'must_send' => FivePerMilleRules::mustSend($r['amount_cents'], $this->rules->int(ContabilitaFiscalRules::FPM_SEND_THRESHOLD, $on)),
            'must_publish' => $this->rules->bool(ContabilitaFiscalRules::FPM_PUBLISH, $on),
            'status_months' => $months,
        ];
    }

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::FivePerMille);
    }

    /** @return list<Contribution> dal più recente */
    public function all(): array
    {
        return array_values($this->connection()->table('app.five_per_mille')->orderByDesc('tax_year')->get()->map(fn (object $r): array => $this->row($r))->all());
    }

    /** @return Contribution|null */
    public function get(string $id): ?array
    {
        $r = Str::isUuid($id) ? $this->connection()->table('app.five_per_mille')->where('id', $id)->first() : null;

        return $r === null ? null : $this->row($r);
    }

    /** @throws LedgerError */
    public function add(int $taxYear, string $amount, int $choices, string $receivedOn): string
    {
        $today = $this->today();
        if (! FivePerMilleRules::validYear($taxYear, $today)) {
            throw new LedgerError('Indica l\'anno di imposta del 5 per mille (ad esempio '.((int) substr($today, 0, 4) - 2).').');
        }
        $cents = Money::parse($amount);
        if ($cents === null || $cents <= 0 || $cents > 10_000_000_000) {
            throw new LedgerError('Indica l\'importo ricevuto.');
        }
        if ($choices < 0 || $choices > 1_000_000) {
            throw new LedgerError('Numero di scelte non valido.');
        }
        $received = self::date($receivedOn) ?? throw new LedgerError('Indica la data in cui è stato accreditato.');
        if ($received > $today) {
            throw new LedgerError('La data dell\'accredito non può essere futura.');
        }
        // Controllo prima di scrivere: in Postgres una violazione di unicità ferma il resto della transazione.
        if ($this->connection()->table('app.five_per_mille')->where('tax_year', $taxYear)->exists()) {
            throw new LedgerError('Il 5 per mille dell\'anno '.$taxYear.' è già registrato.');
        }
        $id = (string) Str::uuid();
        try {
            $this->connection()->table('app.five_per_mille')->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'tax_year' => $taxYear,
                'amount_cents' => $cents, 'choices' => $choices, 'received_on' => $received, 'created_by' => $this->userId()]);
        } catch (UniqueConstraintViolationException) {
            throw new LedgerError('Il 5 per mille dell\'anno '.$taxYear.' è già registrato.');
        }
        $this->audit->record('five_per_mille.added', 'app.five_per_mille', $id, ['tax_year' => $taxYear, 'cents' => $cents]);

        return $id;
    }

    /** Registra il rendiconto sull'utilizzo del contributo. @throws LedgerError */
    public function report(string $id, string $date, string $notes): void
    {
        $row = $this->get($id) ?? throw new LedgerError('5 per mille non trovato.');
        $d = self::date($date) ?? throw new LedgerError('Indica la data del rendiconto.');
        if ($d < $row['received_on']) {
            throw new LedgerError('Il rendiconto non può essere prima dell\'accredito.');
        }
        $notes = trim($notes);
        if ($notes === '') {
            throw new LedgerError('Racconta come è stato usato il 5 per mille.');
        }
        $this->connection()->table('app.five_per_mille')->where('id', $id)->update(['reported_on' => $d, 'report_notes' => mb_substr($notes, 0, 5000), 'updated_at' => now()]);
        $this->audit->record('five_per_mille.reported', 'app.five_per_mille', $id, ['tax_year' => $row['tax_year']]);
    }

    /** Segna la trasmissione all'amministrazione o la pubblicazione sul sito (con l'indirizzo). @throws LedgerError */
    public function mark(string $id, string $what, string $date, ?string $url = null): void
    {
        $row = $this->get($id) ?? throw new LedgerError('5 per mille non trovato.');
        if ($row['reported_on'] === null) {
            throw new LedgerError('Registra prima il rendiconto.');
        }
        $d = self::date($date) ?? throw new LedgerError('Indica la data.');
        if ($what === 'sent') {
            $this->connection()->table('app.five_per_mille')->where('id', $id)->update(['sent_on' => $d, 'updated_at' => now()]);
        } else {
            $url = trim($url ?? '');
            if ($url !== '' && (filter_var($url, FILTER_VALIDATE_URL) === false || ! preg_match('#^https?://#i', $url))) {
                throw new LedgerError('Indirizzo della pagina non valido.');
            }
            $this->connection()->table('app.five_per_mille')->where('id', $id)->update(['published_on' => $d, 'published_url' => $url === '' ? null : mb_substr($url, 0, 500), 'updated_at' => now()]);
        }
        $this->audit->record('five_per_mille.'.($what === 'sent' ? 'sent' : 'published'), 'app.five_per_mille', $id, ['tax_year' => $row['tax_year']]);
    }

    /** @throws LedgerError */
    public function delete(string $id): void
    {
        $row = $this->get($id) ?? throw new LedgerError('5 per mille non trovato.');
        if ($row['reported_on'] !== null) {
            throw new LedgerError('Un contributo già rendicontato non si elimina: il rendiconto si conserva per '.FivePerMilleRules::KEEP_YEARS.' anni.');
        }
        $this->connection()->table('app.five_per_mille')->where('id', $id)->delete();
        $this->audit->record('five_per_mille.deleted', 'app.five_per_mille', $id, ['tax_year' => $row['tax_year']]);
    }

    /**
     * Contributi con il rendiconto scaduto o in scadenza, o rendicontati ma non ancora pubblicati (o trasmessi, se dovuto).
     *
     * @return list<array{tax_year: int, status: string, due: string, todo: string}>
     */
    public function alerts(?string $today = null): array
    {
        $today ??= $this->today();
        $out = [];
        foreach ($this->all() as $r) {
            $t = $this->terms($r);
            $status = FivePerMilleRules::status($r, $today, $t['status_months']);
            if ($status === FivePerMilleRules::OVERDUE || $status === FivePerMilleRules::DUE_SOON) {
                $out[] = ['tax_year' => $r['tax_year'], 'status' => $status, 'due' => $t['due'], 'todo' => 'rendiconto'];
            } elseif ($status === FivePerMilleRules::REPORTED) {
                if ($t['must_send'] && $r['sent_on'] === null) {
                    $out[] = ['tax_year' => $r['tax_year'], 'status' => $status, 'due' => $t['send_by'], 'todo' => 'trasmissione'];
                }
                if ($t['must_publish'] && $r['published_on'] === null) {
                    $out[] = ['tax_year' => $r['tax_year'], 'status' => $status, 'due' => $t['publish_by'], 'todo' => 'pubblicazione'];
                }
            }
        }

        return $out;
    }

    public function remindersOn(): bool
    {
        return $this->settings->get(self::REMINDERS_KEY) !== 'off';
    }

    public function saveReminders(bool $on): void
    {
        $this->settings->set(self::REMINDERS_KEY, $on ? null : 'off');
        $this->audit->record('five_per_mille.reminders', null, null, ['on' => $on]);
    }

    public function customText(): string
    {
        $t = $this->settings->get(self::TEXT_KEY);

        return is_string($t) ? $t : '';
    }

    public function saveText(string $text): void
    {
        $text = mb_substr(trim($text), 0, 1000);
        $this->settings->set(self::TEXT_KEY, $text === '' ? null : $text);
        $this->audit->record('five_per_mille.text', null, null, []);
    }

    /** Il messaggio per i soci, con il nome e il codice fiscale dell'associazione. */
    public function text(): string
    {
        $name = $this->connection()->table('app.orgs')->value('name');
        $cf = $this->settings->get('ente.tax_code');

        return FivePerMilleRules::text($this->customText(), is_string($name) ? $name : '', is_string($cf) ? $cf : '');
    }

    public function taxCode(): string
    {
        $cf = $this->settings->get('ente.tax_code');

        return is_string($cf) ? trim($cf) : '';
    }

    /** @return Contribution */
    private function row(object $r): array
    {
        $s = static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null;
        $d = static fn (mixed $v): ?string => is_string($v) ? substr($v, 0, 10) : null;

        return [
            'id' => $s($r->id ?? null) ?? '',
            'tax_year' => is_numeric($r->tax_year ?? null) ? (int) $r->tax_year : 0,
            'amount_cents' => is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0,
            'choices' => is_numeric($r->choices ?? null) ? (int) $r->choices : 0,
            'received_on' => $d($r->received_on ?? null) ?? '',
            'reported_on' => $d($r->reported_on ?? null),
            'report_notes' => $s($r->report_notes ?? null),
            'sent_on' => $d($r->sent_on ?? null),
            'published_on' => $d($r->published_on ?? null),
            'published_url' => $s($r->published_url ?? null),
        ];
    }

    private static function date(string $v): ?string
    {
        $v = trim($v);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $dt !== false && $dt->format('Y-m-d') === $v ? $v : null;
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
