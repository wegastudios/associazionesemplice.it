<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Http\Controllers;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Core\Contracts\Input;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Services\ChargeService;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Documenti\Contracts\QrCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Incasso dal vivo nella moneta interna (dal plugin, CreditsFront::charge_form): lo staff mostra un QR, il socio conferma. */
final readonly class ChargesController
{
    public function __construct(
        private CreditService $credits,
        private ChargeService $charges,
        private Activities $activities,
    ) {}

    public function index(Request $request): Response
    {
        $this->assertEnabled();
        $name = $this->credits->coinName();
        $id = $request->string('addebito')->toString();
        $c = $id !== '' ? $this->charges->byId($id) : null;
        $url = $c === null ? null : $this->charges->qrUrl($c['code']);

        return Inertia::render('Crediti/Incasso', [
            'coin' => ['singular' => $name->singular, 'plural' => $name->plural],
            'activities' => array_map(static fn (array $a): array => $a + ['label' => $a['name'].' ('.$name->n($a['credits']).')'], $this->activities->creditPrices()),
            'charge' => $c === null || ! $this->mayWatch($request, $c['staff_user_id']) ? null : [
                'id' => $c['id'], 'amount' => $name->n($c['credits']), 'label' => $c['label'], 'state' => ChargeService::state($c),
                'payer' => $this->charges->payerName($c['payer_person_id']),
                'qr' => $url === null ? null : QrCode::svg($url, 4, 'QR per pagare '.$name->n($c['credits'])),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate([
            'credits' => ['nullable', 'integer', 'between:0,100000'],
            'label' => ['nullable', 'string', 'max:190'],
            'activity_id' => ['nullable', 'uuid'],
        ]));
        $user = $request->user()?->getAuthIdentifier();
        try {
            $c = $this->charges->create(is_numeric($n = Input::raw($data, 'credits')) ? (int) $n : 0, Input::optionalString($data, 'label') ?? '',
                Input::optionalString($data, 'activity_id'), is_string($user) ? $user : '');
        } catch (CreditError $e) {
            throw ValidationException::withMessages(['credits' => $e->getMessage()]);
        }

        return redirect('/gestionale/crediti/incasso?addebito='.$c['id']);
    }

    /** Lo stato per lo schermo dello staff (ogni 2 secondi): solo chi ha creato l'addebito o la segreteria. */
    public function status(Request $request, string $charge): JsonResponse
    {
        $this->assertEnabled();
        $c = $this->charges->byId($charge);
        if ($c === null || ! $this->mayWatch($request, $c['staff_user_id'])) {
            abort(404);
        }

        return response()->json(['state' => ChargeService::state($c), 'payer' => $this->charges->payerName($c['payer_person_id'])]);
    }

    public function cancel(Request $request, string $charge): RedirectResponse
    {
        $this->assertEnabled();
        $c = $this->charges->byId($charge);
        if ($c === null || ! $this->mayWatch($request, $c['staff_user_id'])) {
            abort(404);
        }
        try {
            $this->charges->cancel($c['id']);
        } catch (CreditError $e) {
            throw ValidationException::withMessages(['credits' => $e->getMessage()]);
        }

        return redirect('/gestionale/crediti/incasso')->with('status', 'Addebito annullato.');
    }

    private function mayWatch(Request $request, string $staffUserId): bool
    {
        $user = $request->user();

        return $user !== null && ($user->getAuthIdentifier() === $staffUserId || $user->can('accounting.edit'));
    }

    private function assertEnabled(): void
    {
        if (! $this->credits->enabled()) {
            abort(404);
        }
    }
}
