<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Core\Contracts\DemoScale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Allegati dei movimenti di prima nota (passo E9a, dal plugin): aggiunta, apertura e «Togli». Spenti con SAAS_LEDGER_ATTACHMENTS
 * (le rotte rispondono 404; i file già caricati restano).
 */
final readonly class LedgerAttachmentsController
{
    public function __construct(private TransactionAttachments $attachments) {}

    public function store(Request $request, string $transaction): RedirectResponse
    {
        $this->enabled();
        $files = self::uploaded($request);
        try {
            $n = $this->attachments->add($transaction, $files);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $n === 1 ? '1 allegato aggiunto.' : $n.' allegati aggiunti.');
    }

    public function download(string $attachment): StreamedResponse
    {
        $this->enabled();
        try {
            return $this->attachments->download($attachment);
        } catch (LedgerError) {
            abort(404);
        }
    }

    public function remove(string $attachment): RedirectResponse
    {
        $this->enabled();
        try {
            $this->attachments->remove($attachment);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Allegato tolto dall\'elenco (resta nel registro delle azioni).');
    }

    /**
     * I file del campo «files[]» (anche uno solo), così come sono arrivati: i controlli e i messaggi li fa TransactionAttachments.
     *
     * @return list<UploadedFile>
     */
    public static function uploaded(Request $request): array
    {
        $raw = $request->file('files');
        $list = $raw instanceof UploadedFile ? [$raw] : (is_array($raw) ? $raw : []);
        $out = [];
        foreach ($list as $f) {
            if ($f instanceof UploadedFile) {
                $out[] = $f;
            }
        }
        if ($out !== [] && DemoScale::uploadsOff()) {
            throw ValidationException::withMessages(['ledger' => DemoScale::UPLOADS_OFF]);
        }

        return $out;
    }

    private function enabled(): void
    {
        if (! $this->attachments->enabled()) {
            abort(404);
        }
    }
}
