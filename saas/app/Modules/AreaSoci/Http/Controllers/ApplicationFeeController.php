<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Payments\ApplicationPaymentsService;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Services\MemberAccessError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\ApplicationQuota;
use App\Modules\Soci\Services\ApplicationService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Pagina pubblica per pagare la quota associativa con la domanda di adesione (dal plugin): /adesione/{indirizzo}/quota/{link}.
 * Il link arriva nell'email di ricevuta della domanda, è firmato e vale 14 giorni. Esiste solo con l'opzione accesa (spenta di
 * partenza), un metodo di pagamento pronto e una domanda confermata e ancora in esame. Il pagamento resta trattenuto finché la
 * segreteria decide: accolta, entra in prima nota; respinta, si restituisce.
 */
final readonly class ApplicationFeeController
{
    public function __construct(
        private OrgDirectory $directory,
        private OrgContext $context,
        private OrgSettings $settings,
        private OnlinePayments $payments,
        private ApplicationQuota $applications,
    ) {}

    public function show(string $slug, string $token): Response
    {
        [$org, $id, $info] = $this->enter($slug, $token, true);
        $paid = $this->payments->applicationPaid($id);

        return Inertia::render('AreaSoci/AdesioneQuota', [
            'org' => ['name' => $org['name'], 'slug' => $slug],
            'token' => $token,
            'name' => $info['name'],
            'amount' => Money::format($info['fee_cents']),
            'providers' => $this->payments->providers(),
            'paid' => $paid !== null && in_array($paid['status'], ['held', 'settled'], true),
        ]);
    }

    public function pay(Request $request, string $slug, string $token): SymfonyResponse
    {
        [$org, $id, $info] = $this->enter($slug, $token, true);
        $provider = $request->string('provider')->toString();
        $email = filter_var($info['email'], FILTER_VALIDATE_EMAIL) === false ? null : $info['email'];

        try {
            $url = $this->payments->applicationCheckout($id, $info['fee_cents'], $info['name'], $provider, $email, $request->getSchemeAndHttpHost(), '/adesione/'.$slug.'/quota/'.$token, $org['name']);
        } catch (MemberAccessError $e) {
            throw ValidationException::withMessages(['provider' => $e->getMessage()]);
        }

        return Inertia::location($url);
    }

    public function result(string $slug, string $token, string $payment): Response
    {
        [$org, $id] = $this->enter($slug, $token, false);
        $p = $this->payments->confirmApplication($payment, $id) ?? abort(404);

        return Inertia::render('AreaSoci/AdesioneQuotaEsito', [
            'org' => ['name' => $org['name'], 'slug' => $slug],
            'token' => $token,
            'payment' => ['amount' => Money::format($p['amount_cents']), 'status' => $p['status']],
        ]);
    }

    public function cancelled(string $slug, string $token, string $payment): SymfonyResponse
    {
        [, $id] = $this->enter($slug, $token, false);
        $this->payments->cancelApplication($payment, $id);

        return redirect()->route('application.pay', ['slug' => $slug, 'token' => $token])->with('status', 'Pagamento annullato: non è stato addebitato nulla.');
    }

    /**
     * @return array{0: array{id: string, name: string}, 1: string, 2: array{status: string, person_id: string|null, name: string, email: string, fee_cents: int}}
     */
    private function enter(string $slug, string $token, bool $open): array
    {
        $org = $this->directory->activeBySlug($slug);
        abort_if($org === null, 404);
        $this->context->enter($org['id']);
        $id = ApplicationPaymentsService::verify($token);
        abort_if($id === null, 404);
        abort_unless($this->settings->get(ApplicationService::PAY_ONLINE) === true && $this->payments->providers() !== [], 404);
        $info = $this->applications->quotaInfo($id);
        abort_if($info === null, 404);
        // Per pagare la domanda dev'essere ancora in esame e la quota impostata; chi torna dal pagamento arriva comunque alla sua pagina.
        abort_if($open && ($info['status'] !== 'pending' || $info['fee_cents'] <= 0), 404);

        return [$org, $id, $info];
    }
}
