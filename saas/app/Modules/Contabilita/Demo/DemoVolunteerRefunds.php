<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Demo;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Dati finti per provare sulla demo i rimborsi ai volontari (passo E8b), solo con l'interruttore acceso: per il primo
 * volontario tre richieste, una spesa documentata approvata (con uno scontrino finto in PDF, o un'autocertificazione se
 * il file non si salva), un'autocertificazione di 8,00 € da approvare e una pagata dal conto in banca.
 */
final readonly class DemoVolunteerRefunds implements DemoSeeder
{
    public function __construct(
        private VolunteerRefundService $refunds,
        private Ledger $ledger,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function order(): int
    {
        return 95; // dopo la prima nota (le uscite di contorno non contano il pagamento del rimborso)
    }

    public function seed(string $orgId): void
    {
        if (! $this->refunds->enabled()) {
            return;
        }
        $c = $this->db->connection($this->context->require()->connection);
        $volunteer = $c->table('app.people')->where('type', 'volunteer')->whereNull('deleted_at')->whereNull('anonymized_at')->orderBy('card_number')->value('id');
        $accounts = array_column($this->ledger->openAccounts(), 'id');
        $account = $accounts[1] ?? $accounts[0] ?? null;
        if (! is_string($volunteer) || ! is_string($account)) {
            return;
        }
        $start = DemoScale::day(DemoScale::currentYear(), 0);
        $date = static fn (int $daysAgo): string => max($start, now('Europe/Rome')->subDays($daysAgo)->toDateString());

        try {
            $documented = $this->documented($volunteer, $date(12));
            $this->refunds->approve($documented, null);

            $this->refunds->request($volunteer, RefundRules::SELFCERT, $date(3), 'Spese di trasporto per la gara sociale (dato di esempio)', '8,00', null, null);

            $paid = $this->refunds->request($volunteer, RefundRules::SELFCERT, $date(20), 'Piccole spese per la festa di inizio anno (dato di esempio)', '6,50', null, null)['id'];
            $this->refunds->approve($paid, null);
            $this->refunds->pay($paid, $account, now('Europe/Rome')->toDateString(), null);
        } catch (Throwable $e) {
            report($e); // la demo resta provabile anche senza i rimborsi d'esempio
        }
    }

    /** La spesa documentata con uno scontrino finto; se il file non si salva, un'autocertificazione. */
    private function documented(string $volunteer, string $date): string
    {
        $dir = storage_path('app/tmp');
        $path = $dir.'/rimb-'.bin2hex(random_bytes(16)).'.pdf';
        try {
            if ((is_dir($dir) || mkdir($dir, 0700, true)) && file_put_contents($path, "%PDF-1.4\n% Scontrino di esempio della demo\n%%EOF\n") !== false) {
                return $this->refunds->request($volunteer, RefundRules::DOCUMENTED, $date, 'Cancelleria per la segreteria (dato di esempio)', '23,40', null,
                    new UploadedFile($path, 'scontrino-esempio.pdf', 'application/pdf', null, true))['id'];
            }
        } catch (Throwable $e) {
            report($e);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        return $this->refunds->request($volunteer, RefundRules::SELFCERT, $date, 'Cancelleria per la segreteria (dato di esempio)', '9,40', null, null)['id'];
    }
}
