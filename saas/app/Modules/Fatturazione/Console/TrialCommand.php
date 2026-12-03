<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Console;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\InvoiceLine;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Data\Payment;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Services\EInvoiceService;
use App\Modules\Fatturazione\Services\InvoiceInvalid;
use App\Modules\Fatturazione\Services\QuotaExceeded;
use App\Modules\Fatturazione\Services\SellerProfile;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Prova dell'invio sull'associazione indicata: una fattura inventata (cliente fittizio, 100 € + IVA) viene creata,
 * emessa, inviata al ponte e seguita fino all'esito. Serve a provare il ponte (simulato) in produzione, solo con la
 * funzione accesa su quell'associazione. Ogni lancio consuma una fattura della sua quota. Non si usa su associazioni vere.
 */
#[AsCommand(name: 'saas:einvoice:trial')]
final class TrialCommand extends Command
{
    protected $signature = 'saas:einvoice:trial {slug : sottodominio dell\'associazione di prova} {--waits=15 : quante volte chiedere lo stato}';

    protected $description = 'Prova l\'invio di una fattura inventata dal ponte (simulato) fino all\'esito, su un\'associazione di prova';

    public function handle(OrgDirectory $directory, OrgContext $context, SdiBridge $bridge, Features $features): int
    {
        $slug = $this->argument('slug');
        $org = is_string($slug) ? $directory->activeBySlug($slug) : null;
        if ($org === null) {
            $this->error('Associazione non trovata o non attiva.');

            return self::FAILURE;
        }
        if (! $features->enabled(Feature::EInvoice, $org['id'])) {
            $this->error('La fattura elettronica è spenta (SAAS_EINVOICE) per questa associazione.');

            return self::FAILURE;
        }
        $this->line('Ponte: '.$bridge::class.' · associazione: '.$org['name']);
        $waits = max(1, min(60, (int) $this->option('waits')));

        try {
            return $context->run($org['id'], fn (): int => $this->runTrial($waits));
        } catch (InvoiceInvalid $e) {
            $this->error('Fattura non valida: '.implode(' ', $e->errors));
        } catch (QuotaExceeded $e) {
            $this->error('Quota: '.$e->getMessage());
        } catch (Throwable $e) {
            $this->error(get_class($e).': '.$e->getMessage());
        }

        return self::FAILURE;
    }

    private function runTrial(int $waits): int
    {
        $service = app(EInvoiceService::class);
        $seller = app(SellerProfile::class);
        $buyer = new Party('Cliente di prova S.r.l.', null, null, '01234567897', null, 'Via di Prova 1', null, '20121', 'Milano', 'MI');
        $invoice = new Invoice(
            'TD01', '', now('Europe/Rome')->toDateString(), $seller->party(), $seller->regime(), $buyer, '0000000', null,
            [new InvoiceLine('Prova del ponte (fattura inventata)', 1000, 10000, 22)], false,
            new Payment('MP05', null, null), ['Prova tecnica: nessun valore fiscale.'],
        );

        $row = $service->createDraft($invoice);
        $row = $service->issue($row->id);
        // Il log del workflow è pubblico: niente nome del file (contiene il codice fiscale del cedente), solo il numero.
        $this->line("Emessa: {$row->number}");
        $row = $service->send($row->id);
        $this->line("Inviata al ponte: {$row->bridge_id}");

        for ($i = 0; $i < $waits; $i++) {
            $row = $service->refresh($row->id);
            $this->line("  stato: {$row->status}");
            if (in_array($row->status, ['accepted', 'refused', 'rejected', 'impossible', 'undelivered'], true)) {
                break;
            }
            sleep(2);
        }
        foreach (EInvoiceEvent::query()->where('einvoice_id', $row->id)->orderBy('created_at')->get() as $e) {
            $this->line("  - {$e->kind}: {$e->detail}");
        }
        $final = EInvoice::query()->findOrFail($row->id)->status;
        $this->line("Esito: {$final}");

        return in_array($final, ['accepted', 'delivered', 'undelivered'], true) ? self::SUCCESS : self::FAILURE;
    }
}
