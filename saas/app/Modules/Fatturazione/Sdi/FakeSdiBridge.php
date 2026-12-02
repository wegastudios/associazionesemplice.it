<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Sdi;

use App\Modules\Fatturazione\Contracts\BridgeStatus;
use App\Modules\Fatturazione\Contracts\IncomingInvoice;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Contracts\SdiState;

/**
 * Ponte finto per le prove e lo sviluppo: tiene gli invii in memoria e non esce mai dal processo. Una fattura inviata
 * parte «in coda»; le notifiche dello SDI si simulano con `simulate()`. `failNext()` fa rifiutare il prossimo invio.
 * Come il ponte vero, l'invio è idempotente sul `clientRef`.
 */
final class FakeSdiBridge implements SdiBridge
{
    /** @var array<string, array{org: string, file: string, xml: string, status: BridgeStatus}> */
    private array $sent = [];

    /** @var array<string, string> org|clientRef => bridgeId */
    private array $refs = [];

    /** @var list<array{org: string, invoice: IncomingInvoice}> */
    private array $incoming = [];

    private ?SdiBridgeError $failure = null;

    private int $counter = 0;

    public function send(string $orgId, string $clientRef, string $fileName, string $xml): string
    {
        if ($this->failure !== null) {
            $error = $this->failure;
            $this->failure = null;

            throw $error;
        }
        $key = $orgId.'|'.$clientRef;
        if (isset($this->refs[$key])) {
            return $this->refs[$key];
        }
        $id = 'fake-'.(++$this->counter);
        $this->sent[$id] = ['org' => $orgId, 'file' => $fileName, 'xml' => $xml, 'status' => new BridgeStatus(SdiState::Queued)];
        $this->refs[$key] = $id;

        return $id;
    }

    public function status(string $orgId, string $bridgeId): BridgeStatus
    {
        $row = $this->sent[$bridgeId] ?? null;
        if ($row === null || $row['org'] !== $orgId) {
            throw new SdiBridgeError('Invio sconosciuto.', 'bridge_id_sconosciuto');
        }

        return $row['status'];
    }

    public function incoming(string $orgId, ?string $after, int $limit = 50): array
    {
        $out = [];
        $seen = $after === null;
        foreach ($this->incoming as $row) {
            if ($row['org'] !== $orgId) {
                continue;
            }
            if ($seen) {
                $out[] = $row['invoice'];
            } elseif ($row['invoice']->id === $after) {
                $seen = true;
            }
        }

        return array_slice($out, 0, max(1, min(50, $limit)));
    }

    /** Simula una notifica dello SDI su un invio. */
    public function simulate(string $bridgeId, SdiState $state, ?string $notice = null): void
    {
        if (! isset($this->sent[$bridgeId])) {
            throw new SdiBridgeError('Invio sconosciuto.', 'bridge_id_sconosciuto');
        }
        $this->sent[$bridgeId]['status'] = new BridgeStatus($state, $notice);
    }

    /** Il prossimo invio viene rifiutato con questo messaggio (da riprovare se `$retryable`). */
    public function failNext(string $message, string $code = 'fornitore_non_disponibile', bool $retryable = false): void
    {
        $this->failure = new SdiBridgeError($message, $code, $retryable);
    }

    /** Simula l'arrivo di una fattura passiva. */
    public function receive(string $orgId, IncomingInvoice $invoice): void
    {
        $this->incoming[] = ['org' => $orgId, 'invoice' => $invoice];
    }

    /** XML consegnato al ponte per un invio (per le prove). */
    public function xmlOf(string $bridgeId): ?string
    {
        return $this->sent[$bridgeId]['xml'] ?? null;
    }
}
