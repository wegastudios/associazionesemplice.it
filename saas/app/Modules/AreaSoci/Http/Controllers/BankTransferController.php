<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Mail\BankMail;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\BankTransfer;
use App\Modules\Core\Contracts\Iban;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\MailText;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Soci\Contracts\MemberProfiles;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Il bonifico: le coordinate che l'amministratore scrive in «Pagamenti online» e l'invio al socio che le chiede. */
final readonly class BankTransferController
{
    public function __construct(
        private BankTransfer $bank,
        private OrgSettings $settings,
        private OrgContext $context,
        private OrgContacts $contacts,
        private DatabaseManager $db,
        private AuditLog $audit,
        private CurrentMember $current,
        private MemberProfiles $profiles,
        private OnlinePayments $payments,
    ) {}

    public function update(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'enabled' => ['boolean'], 'in_reminders' => ['boolean'], 'title' => ['nullable', 'string', 'max:80'], 'note' => ['nullable', 'string', 'max:400'],
            'accounts' => ['array', 'max:'.BankTransfer::MAX_ACCOUNTS], 'accounts.*' => ['array'],
            'accounts.*.label' => ['nullable', 'string', 'max:60'], 'accounts.*.holder' => ['nullable', 'string', 'max:120'],
            'accounts.*.iban' => ['nullable', 'string', 'max:40'], 'accounts.*.bic' => ['nullable', 'string', 'max:20'],
            'accounts.*.bank' => ['nullable', 'string', 'max:80'], 'accounts.*.note' => ['nullable', 'string', 'max:200'],
        ]));
        $rows = is_array($data['accounts'] ?? null) ? array_values($data['accounts']) : [];
        foreach ($rows as $i => $row) {
            $iban = is_array($row) && is_string($row['iban'] ?? null) ? trim($row['iban']) : '';
            if ($iban !== '' && ! Iban::isValid($iban)) {
                throw ValidationException::withMessages(['accounts.'.$i.'.iban' => 'Conto '.($i + 1).': l\'IBAN non è valido (controlla le cifre).']);
            }
        }
        $accounts = BankTransfer::clean($rows);
        $enabled = Input::bool($data, 'enabled', false);
        if ($enabled && $accounts === []) {
            throw ValidationException::withMessages(['accounts.0.iban' => 'Per attivare il bonifico scrivi almeno un IBAN.']);
        }
        $old = array_column($this->bank->accounts(), 'iban');

        $this->settings->set(BankTransfer::ENABLED, $enabled);
        $this->settings->set(BankTransfer::IN_REMINDERS, Input::bool($data, 'in_reminders', false));
        $this->settings->set(BankTransfer::TITLE, trim(Input::optionalString($data, 'title') ?? ''));
        $this->settings->set(BankTransfer::NOTE, trim(Input::optionalString($data, 'note') ?? ''));
        $this->settings->set(BankTransfer::ACCOUNTS, (string) json_encode($accounts, JSON_UNESCAPED_UNICODE));
        $this->tellAdmins($old, array_column($accounts, 'iban'), $request->user()?->email);

        return back()->with('status', 'Coordinate per il bonifico salvate.');
    }

    /** Il socio si fa mandare le coordinate, sempre e solo al proprio indirizzo. */
    public function send(): RedirectResponse
    {
        abort_unless($this->bank->enabled(), 404);
        $member = $this->current->require();
        $details = $this->profiles->details($member['person']);
        $card = $this->profiles->card($member['person']) ?? abort(404);
        $email = $details['email'] ?? null;
        if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['ledger' => 'Non risulta un\'email per il tuo profilo: chiedi alla segreteria di aggiungerla.']);
        }
        $dues = $this->payments->dues($this->current->ids());
        $lines = ['Ciao '.$card['first_name'].',', '', 'ecco le coordinate per pagare con bonifico a '.$member['org_name'].'.', ''];
        if ($dues !== []) {
            $lines[] = 'Da pagare:';
            foreach ($dues as $d) {
                $lines[] = '- '.$d['label'].': '.Money::format($d['amount_cents']);
            }
            $lines[] = 'Totale: '.Money::format(array_sum(array_column($dues, 'amount_cents')));
            $lines[] = '';
        }
        $lines = [...$lines, ...$this->bank->lines(BankTransfer::reason($card['last_name'], $card['first_name'], array_column($dues, 'label'))), '',
            'Se non hai chiesto tu questo messaggio, ignoralo: le coordinate sono quelle dell\'associazione.'];
        $this->mail($email, new BankMail(MailText::plain($member['org_name']), 'Coordinate per il bonifico', implode("\n", $lines), $this->contacts->email()));
        $this->audit->record('bank.emailed', 'app.people', $member['person']);

        return back()->with('status', 'Ti abbiamo mandato le coordinate per email.');
    }

    /** @param  list<string>  $list */
    private static function masked(array $list): string
    {
        return $list === [] ? 'nessuna' : implode(', ', array_map(Iban::mask(...), $list));
    }

    /**
     * Un cambio degli IBAN si registra (mascherato) e si segnala a titolari e amministratori: un accesso rubato non
     * può cambiare il conto in silenzio.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function tellAdmins(array $old, array $new, ?string $who): void
    {
        if ($old === $new) {
            return;
        }
        $this->audit->record('bank.changed', 'app.settings', null, ['prima' => self::masked($old), 'dopo' => self::masked($new)]);
        $org = $this->context->require()->id;
        $db = $this->db->connection('pgsql');
        $name = $db->table('core.orgs')->where('id', $org)->value('name');
        $emails = $db->table('core.org_users as m')->join('core.users as u', 'u.id', '=', 'm.user_id')
            ->where('m.org_id', $org)->whereIn('m.role', [OrgRole::Owner->value, OrgRole::Admin->value])->pluck('u.email')->all();
        $body = 'Le coordinate bancarie mostrate ai soci sono state modificate'.($who === null ? '' : ' da '.$who).".\n\nPrima: ".self::masked($old)."\nDopo: ".self::masked($new)
            ."\n\nSe nessuno di voi l'ha fatto, cambiate subito le password e controllate le impostazioni dei pagamenti.";
        foreach ($emails as $email) {
            if (is_string($email)) {
                $this->mail($email, new BankMail(MailText::plain(is_string($name) ? $name : ''), 'Modificate le coordinate bancarie', $body));
            }
        }
    }

    private function mail(string $to, BankMail $mail): void
    {
        MailQueue::sendNowOrQueue(QueuedMail::mailable($to, $mail, MailQueue::URGENT, now()->addHours(MailQueue::BULK_RETRY_HOURS)));
    }
}
