<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Xml\PassiveParser;

/**
 * Scarica dal ponte le fatture passive dell'associazione corrente e le tiene nella casella. Riprende da dove era arrivato
 * (l'ultimo identificativo si ricorda nelle impostazioni) e non scarica due volte lo stesso file. La ricezione non passa
 * mai dalla quota: ricevere è sempre possibile, anche con il pacchetto esaurito.
 */
final class InboxService
{
    /** Chiave in OrgSettings dell'ultimo file scaricato. */
    public const CURSOR_KEY = 'einvoice.inbox_cursor';

    /** Giri di scarico (da 50 file) per volta: il resto alla prossima. */
    private const MAX_ROUNDS = 20;

    public function __construct(
        private readonly SdiBridge $bridge,
        private readonly OrgContext $context,
        private readonly OrgSettings $settings,
    ) {}

    /**
     * @return int quante fatture nuove sono arrivate
     *
     * @throws SdiBridgeError se il ponte non risponde (si riprova al prossimo giro)
     */
    public function fetch(): int
    {
        $orgId = $this->context->require()->id;
        $saved = $this->settings->get(self::CURSOR_KEY);
        $cursor = is_string($saved) && $saved !== '' ? $saved : null;
        $new = 0;

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $items = $this->bridge->incoming($orgId, $cursor, 50);
            if ($items === []) {
                break;
            }
            foreach ($items as $item) {
                if (! EInvoiceInbox::query()->where('bridge_id', $item->id)->exists()) {
                    $data = PassiveParser::parse($item->xml);
                    EInvoiceInbox::create([
                        'bridge_id' => $item->id, 'file_name' => $item->fileName, 'received_at' => $item->receivedAt, 'xml' => $item->xml,
                        'doc_type' => $data['doc_type'], 'number' => $data['number'], 'issue_date' => $data['date'],
                        'supplier_name' => $data['supplier_name'], 'supplier_vat' => $data['supplier_vat'],
                        'supplier_tax_code' => $data['supplier_tax_code'], 'total_cents' => $data['total_cents'],
                        'parse_error' => $data['error'], 'status' => 'new',
                    ]);
                    $new++;
                }
                $cursor = $item->id;
            }
            // Si ricorda subito dove si è arrivati: se un giro successivo si ferma, non si riparte da capo.
            $this->settings->set(self::CURSOR_KEY, $cursor);
            if (count($items) < 50) {
                break;
            }
        }

        return $new;
    }
}
