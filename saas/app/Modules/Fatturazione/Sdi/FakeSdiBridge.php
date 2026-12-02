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
 */
final class FakeSdiBridge implements SdiBridge
{
    /** @var array<string, array{org: string, file: string, xml: string, status: BridgeStatus}> */
    private array $sent = [];

    /** @var list<array{org: string, invoice: IncomingInvoice}> */
    private array $incoming = [];

    private ?string $failure = null;

    private int $counter = 0;

    public function send(string $orgId, string $fileName, string $xml): string
    {
        if ($this->failure !== null) {
            $message = $this->failure;
            $this->failure = null;

            throw new SdiBridgeError($message);
        }
        $id = 'fake-'.(++$this->counter);
        $this->sent[$id] = ['org' => $orgId, 'file' => $fileName, 'xml' => $xml, 'status' => new BridgeStatus(SdiState::Queued)];

        return $id;
    }

    public function status(string $orgId, string $bridgeId): BridgeStatus
    {
        $row = $this->sent[$bridgeId] ?? null;
        if ($row === null || $row['org'] !== $orgId) {
            throw new SdiBridgeError('Invio sconosciuto.');
        }

        return $row['status'];
    }

    public function incoming(string $orgId, ?string $after): array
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

        return $out;
    }

    /** Simula una notifica dello SDI su un invio. */
    public function simulate(string $bridgeId, SdiState $state, ?string $notice = null): void
    {
        if (! isset($this->sent[$bridgeId])) {
            throw new SdiBridgeError('Invio sconosciuto.');
        }
        $this->sent[$bridgeId]['status'] = new BridgeStatus($state, $notice);
    }

    /** Il prossimo invio viene rifiutato con questo messaggio. */
    public function failNext(string $message): void
    {
        $this->failure = $message;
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
