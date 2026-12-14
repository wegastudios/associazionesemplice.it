<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\HubRejectedException;
use App\Exceptions\HubUnavailableException;
use App\Exceptions\SupportException;
use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\Topic;
use App\Services\Site\TicketService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Ticket aperti dal gestionale (non da un cliente): per esempio un modulo script da far approvare allo staff.
 * Firmati con il segreto condiviso (VerifySaasSignature), idempotenti su request_uuid. Vedi docs/SAAS_TICKETS.md.
 */
class SaasTicketController extends Controller
{
    /** Apre il ticket (201) o restituisce quello gia aperto con lo stesso request_uuid (200). */
    public function store(Request $request, TicketService $tickets): JsonResponse
    {
        $data = $request->validate([
            'request_uuid' => 'required|uuid',
            'entity' => 'required|string|max:150',
            'entity_email' => 'nullable|email|max:190',
            'subject' => 'required|string|max:200',
            'body' => 'required|string|min:10|max:10000',
            'priority' => 'nullable|integer|between:3,4',
            'module_id' => 'required|string|max:64',
            'staff_url' => ['required', 'url:https', 'max:500'],
            'topic' => 'nullable|string|max:120',
        ]);

        if ($existing = SupportTicket::query()->where('request_uuid', $data['request_uuid'])->first()) {
            return response()->json(['data' => $this->present($existing)]);
        }

        $body = $data['body']."\n\nEnte: {$data['entity']}\nRiferimento: {$data['module_id']}\nPagina di revisione per lo staff: {$data['staff_url']}";

        try {
            $ticket = $tickets->open([
                'request_uuid' => $data['request_uuid'],
                'subject' => $data['subject'],
                'body' => $body,
                'customer_name' => $data['entity'],
                'customer_email' => $data['entity_email'] ?? (string) (config('support.notify_emails')[0] ?? 'info@wegastudios.com'),
                'topic_id' => isset($data['topic']) ? Topic::query()->where('name', $data['topic'])->value('id') : null,
                'priority' => (int) ($data['priority'] ?? 3),
                'portal_context' => ['saas' => [
                    'entity' => $data['entity'],
                    'module_id' => $data['module_id'],
                    'staff_url' => $data['staff_url'],
                ]],
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['data' => $this->present(SupportTicket::query()->where('request_uuid', $data['request_uuid'])->firstOrFail())]);
        }

        return response()->json(['data' => $this->present($ticket)], 201);
    }

    /** Chiude il ticket quando lo staff ha deciso (solved o closed), con una nota interna facoltativa. */
    public function update(Request $request, TicketService $tickets, string $requestUuid): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['solved', 'closed'])],
            'note' => 'nullable|string|max:2000',
        ]);

        $ticket = SupportTicket::query()->where('request_uuid', $requestUuid)->whereNotNull('portal_context->saas')->first()
            ?? throw SupportException::of('NOT_FOUND', 'Ticket non trovato.', 404);

        try {
            $tickets->setStatus($ticket, $data['status']);
        } catch (HubUnavailableException) {
            throw SupportException::of('HUB_UNAVAILABLE', 'Hub non raggiungibile: riprova.', 503);
        } catch (HubRejectedException $e) {
            throw SupportException::of($e->errorCode, $e->getMessage(), 422);
        }

        if (! empty($data['note'])) {
            $ticket->messages()->create(['author_type' => 'note', 'author_name' => 'Gestionale', 'body' => $data['note']]);
        }

        return response()->json(['data' => $this->present($ticket->refresh())]);
    }

    /** @return array<string, mixed> */
    private function present(SupportTicket $ticket): array
    {
        return [
            'request_uuid' => $ticket->request_uuid,
            'id' => $ticket->hub_id,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
        ];
    }
}
