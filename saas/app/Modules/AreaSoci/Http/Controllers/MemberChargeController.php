<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\LiveCharges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** La pagina che il socio apre inquadrando il QR dello staff: conferma e paga nella moneta interna (paga chi è entrato). */
final readonly class MemberChargeController
{
    public function __construct(
        private CurrentMember $current,
        private MemberPage $memberPage,
        private LiveCharges $charges,
    ) {}

    public function show(string $code): Response
    {
        return Inertia::render('AreaSoci/PagaQr', [
            'member' => $this->memberPage->props(),
            'code' => $code,
            'charge' => $this->charges->forMember($code, $this->current->require()['person']),
        ]);
    }

    public function pay(string $code): RedirectResponse
    {
        try {
            $message = $this->charges->payAsMember($code, $this->current->require()['person']);
        } catch (CreditError $e) {
            throw ValidationException::withMessages(['charge' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }
}
