<?php

namespace Tests\Feature\Site;

use App\Http\Middleware\VerifySaasSignature;
use App\Mail\NewTicketForStaff;
use App\Mail\TicketReceived;
use App\Models\SupportTicket;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\SiteTestCase;

class SaasTicketTest extends SiteTestCase
{
    private const SECRET = 'segreto-di-prova-lungo-almeno-32-caratteri-ok';

    protected function setUp(): void
    {
        parent::setUp();
        config(['support.saas_tickets.secret' => self::SECRET]);
    }

    private function payload(array $o = []): array
    {
        return $o + [
            'request_uuid' => (string) Str::uuid(),
            'entity' => 'Associazione Prova',
            'subject' => 'Modulo script da approvare',
            'body' => 'L\'ente ha inviato uno script personalizzato.',
            'module_id' => 'mod-42',
            'staff_url' => 'https://gestionale.test/piattaforma/moduli/42',
            'topic' => 'Sito',
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function signed(string $method, string $path, array $payload, ?string $secret = null, ?int $at = null): \Illuminate\Testing\TestResponse
    {
        $body = json_encode($payload);
        $at ??= time();

        return $this->call($method, $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TIMESTAMP' => (string) $at,
            'HTTP_X_SIGNATURE' => VerifySaasSignature::sign($secret ?? self::SECRET, $at, $method, $path, $body),
        ], $body);
    }

    public function test_opens_a_high_priority_ticket_with_reference_and_link(): void
    {
        Mail::fake();
        $this->fakeHub(94000200, [0, 1, 2, 3, 4]);
        User::factory()->create(['email' => 'staff@example.com']);
        Topic::create(['name' => 'Sito', 'slug' => 'sito', 'is_public' => true]);
        $p = $this->payload();

        $this->signed('POST', '/api/v1/saas/tickets', $p)
            ->assertCreated()
            ->assertJsonPath('data.id', 94000200)
            ->assertJsonPath('data.priority', 3);

        $ticket = SupportTicket::firstOrFail();
        $this->assertSame($p['request_uuid'], $ticket->request_uuid);
        $this->assertSame(3, $ticket->priority);
        $this->assertSame('mod-42', $ticket->portal_context['saas']['module_id']);
        $this->assertSame('Sito', $ticket->topic->name);
        $first = $ticket->messages()->value('body');
        $this->assertStringContainsString('mod-42', $first);
        $this->assertStringContainsString($p['staff_url'], $first);
        Mail::assertQueued(NewTicketForStaff::class);
        Mail::assertNotQueued(TicketReceived::class);
    }

    public function test_same_request_uuid_does_not_create_a_duplicate(): void
    {
        Mail::fake();
        $this->fakeHub(94000201, [0, 1, 2, 3, 4]);
        $p = $this->payload();

        $this->signed('POST', '/api/v1/saas/tickets', $p)->assertCreated();
        $this->signed('POST', '/api/v1/saas/tickets', $p)->assertOk()->assertJsonPath('data.id', 94000201);

        $this->assertSame(1, SupportTicket::count());
    }

    public function test_priority_is_lowered_when_the_hub_does_not_allow_it(): void
    {
        Mail::fake();
        Http::fake([
            'hub.test/api/v1/tickets' => Http::sequence()
                ->push(['error' => ['code' => 'PRIORITY_NOT_ALLOWED', 'message' => 'no', 'allowed_priorities' => [0, 1, 2]]], 422)
                ->push(['data' => ['id' => 94000202]], 201),
            'hub.test/api/v1/rules' => Http::response(['data' => ['allowed_priorities' => [0, 1, 2, 3]]]),
        ]);

        $this->signed('POST', '/api/v1/saas/tickets', $this->payload())->assertCreated();

        $this->assertSame(2, SupportTicket::firstOrFail()->priority);
    }

    public function test_hub_down_keeps_the_ticket_pending_with_a_null_id(): void
    {
        Mail::fake();
        Http::fake(['*' => Http::response('', 503)]);

        $this->signed('POST', '/api/v1/saas/tickets', $this->payload())->assertCreated()->assertJsonPath('data.id', null);

        $this->assertNull(SupportTicket::firstOrFail()->hub_id);
    }

    public function test_closes_the_ticket_with_an_internal_note(): void
    {
        Mail::fake();
        $this->fakeHub(94000203, [0, 1, 2, 3, 4]);
        $p = $this->payload();
        $this->signed('POST', '/api/v1/saas/tickets', $p)->assertCreated();

        $this->signed('PATCH', '/api/v1/saas/tickets/'.$p['request_uuid'], ['status' => 'closed', 'note' => 'Approvato dallo staff.'])
            ->assertOk()->assertJsonPath('data.status', 'closed');

        $ticket = SupportTicket::firstOrFail();
        $this->assertSame('closed', $ticket->status);
        $this->assertSame('note', $ticket->messages()->latest('id')->first()->author_type);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['status'] === 'closed');
    }

    public function test_cannot_close_a_ticket_not_opened_by_the_saas(): void
    {
        $ticket = $this->makeTicket();

        $this->signed('PATCH', '/api/v1/saas/tickets/'.$ticket->request_uuid, ['status' => 'closed'])->assertNotFound();
        $this->assertSame('open', $ticket->refresh()->status);
    }

    public function test_rejects_wrong_signature_and_stale_timestamp(): void
    {
        $this->signed('POST', '/api/v1/saas/tickets', $this->payload(), 'un-altro-segreto-lungo-almeno-32-caratteri')->assertUnauthorized();
        $this->signed('POST', '/api/v1/saas/tickets', $this->payload(), null, time() - 3600)->assertUnauthorized();
        $this->postJson('/api/v1/saas/tickets', $this->payload())->assertUnauthorized();

        $this->assertSame(0, SupportTicket::count());
    }

    public function test_a_tampered_body_is_rejected(): void
    {
        $p = $this->payload();
        $at = time();
        $sig = VerifySaasSignature::sign(self::SECRET, $at, 'POST', '/api/v1/saas/tickets', json_encode($p));
        $p['subject'] = 'Altro';

        $this->call('POST', '/api/v1/saas/tickets', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TIMESTAMP' => (string) $at, 'HTTP_X_SIGNATURE' => $sig,
        ], json_encode($p))->assertUnauthorized();
    }

    public function test_without_a_secret_the_endpoint_is_off(): void
    {
        config(['support.saas_tickets.secret' => null]);

        $this->signed('POST', '/api/v1/saas/tickets', $this->payload())->assertNotFound();
    }

    public function test_validation_requires_https_link_and_priority_3_or_4(): void
    {
        $this->signed('POST', '/api/v1/saas/tickets', $this->payload(['staff_url' => 'http://x.test/a']))->assertStatus(422);
        $this->signed('POST', '/api/v1/saas/tickets', $this->payload(['priority' => 1]))->assertStatus(422);
    }
}
