<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Contracts\SdiState;
use App\Modules\Fatturazione\Sdi\FakeSdiBridge;
use App\Modules\Fatturazione\Sdi\PortalSdiBridge;
use App\Modules\Portale\Contracts\PortalSigner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Ponte verso il portale, con risposte simulate: nessuna chiamata di rete vera.

beforeEach(function (): void {
    $this->signer = new class implements PortalSigner
    {
        /** @var list<array{typ: string, claims: array<string, mixed>}> */
        public array $signed = [];

        public function portalUrl(): string
        {
            return 'https://portale.test';
        }

        public function sign(string $typ, array $claims): string
        {
            $this->signed[] = ['typ' => $typ, 'claims' => $claims];

            return 'token-'.count($this->signed);
        }
    };
    app()->instance(PortalSigner::class, $this->signer);
});

it('di partenza il ponte è quello finto: non esce niente', function (): void {
    expect(app(SdiBridge::class))->toBeInstanceOf(FakeSdiBridge::class);
});

it('con la configurazione «portal» usa il ponte del portale', function (): void {
    config(['saas.einvoice_bridge' => 'portal']);
    app()->forgetInstance(SdiBridge::class);
    expect(app(SdiBridge::class))->toBeInstanceOf(PortalSdiBridge::class);
});

it('invia con un token per chiamata, impronta del corpo e client_ref', function (): void {
    Http::fake(['portale.test/*' => Http::response(['bridge_id' => 'sim-abc'], 200)]);
    $id = app(PortalSdiBridge::class)->send('org-1', 'fattura-1', 'IT12345678903_00001.xml', '<p:FatturaElettronica/>');
    expect($id)->toBe('sim-abc');
    Http::assertSent(function (Request $r): bool {
        $body = $r->body();

        return $r->url() === 'https://portale.test/api/saas/v1/sdi/invia' && $r->method() === 'POST'
            && $r->hasHeader('Authorization', 'Bearer token-1') && $r->hasHeader('X-Sdi-Token', 'token-1')
            && json_decode($body, true) === ['file_name' => 'IT12345678903_00001.xml', 'xml' => '<p:FatturaElettronica/>', 'client_ref' => 'fattura-1']
            && $this->signer->signed[0]['claims'] === ['org' => 'org-1', 'op' => 'send', 'sha256' => hash('sha256', $body)]
            && $this->signer->signed[0]['typ'] === 'sdi';
    });
});

it('legge lo stato e traduce «declined» nel nostro «refused»', function (): void {
    Http::fake([
        'portale.test/api/saas/v1/sdi/stato*' => Http::sequence()
            ->push(['bridge_id' => 'sim-abc', 'state' => 'delivered', 'notice' => null, 'updated_at' => '2026-12-02T10:00:00Z'])
            ->push(['bridge_id' => 'sim-abc', 'state' => 'declined', 'notice' => 'Rifiutata dal cliente'])
            ->push(['bridge_id' => 'sim-abc', 'state' => 'boh']),
    ]);
    $bridge = app(PortalSdiBridge::class);
    $a = $bridge->status('org-1', 'sim-abc');
    expect($a->state)->toBe(SdiState::Delivered)->and($a->updatedAt)->toBe('2026-12-02T10:00:00Z');
    $b = $bridge->status('org-1', 'sim-abc');
    expect($b->state)->toBe(SdiState::Refused)->and($b->notice)->toBe('Rifiutata dal cliente');
    expect(fn () => $bridge->status('org-1', 'sim-abc'))->toThrow(SdiBridgeError::class, 'non riconosciuto');
    expect($this->signer->signed[0]['claims'])->toBe(['org' => 'org-1', 'op' => 'status']);
});

it('scarica le passive dal cursore, al massimo 50', function (): void {
    Http::fake(['portale.test/*' => Http::response(['items' => [
        ['id' => 'p1', 'file_name' => 'IT01_1.xml', 'xml' => '<a/>', 'received_at' => '2026-12-02T09:00:00Z'],
        ['id' => 'p2', 'file_name' => 'IT01_2.xml', 'xml' => '<b/>'],
        ['id' => 'incompleta'],
    ]], 200)]);
    $items = app(PortalSdiBridge::class)->incoming('org-1', 'p0', 500);
    expect($items)->toHaveCount(2)->and($items[0]->id)->toBe('p1')->and($items[0]->receivedAt)->toBe('2026-12-02T09:00:00Z');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'passive') && str_contains($r->url(), 'after=p0') && str_contains($r->url(), 'limit=50'));
});

it('distingue gli errori da riprovare da quelli definitivi', function (): void {
    Http::fake([
        'portale.test/*' => Http::sequence()
            ->push(['message' => 'XML non valido.', 'code' => 'xml_non_valido'], 422)
            ->push(['message' => 'Troppe richieste.', 'code' => 'troppe_richieste', 'retry_after' => 30], 429)
            ->push('boom', 502),
    ]);
    $bridge = app(PortalSdiBridge::class);
    try {
        $bridge->send('org-1', 'r', 'f.xml', '<x/>');
        $this->fail('doveva fallire');
    } catch (SdiBridgeError $e) {
        expect($e->getMessage())->toBe('XML non valido.')->and($e->errorCode)->toBe('xml_non_valido')->and($e->retryable)->toBeFalse();
    }
    try {
        $bridge->send('org-1', 'r', 'f.xml', '<x/>');
        $this->fail('doveva fallire');
    } catch (SdiBridgeError $e) {
        expect($e->errorCode)->toBe('troppe_richieste')->and($e->retryable)->toBeTrue();
    }
    try {
        $bridge->send('org-1', 'r', 'f.xml', '<x/>');
        $this->fail('doveva fallire');
    } catch (SdiBridgeError $e) {
        expect($e->retryable)->toBeTrue()->and($e->getMessage())->toContain('502');
    }
});
