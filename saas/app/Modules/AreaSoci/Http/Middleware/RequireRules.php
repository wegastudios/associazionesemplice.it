<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Middleware;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\Soci\Contracts\Regulation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Con il blocco acceso, chi non ha accettato il regolamento in vigore non prenota e non chiede corsi (dal plugin). */
final readonly class RequireRules
{
    public const BLOCKED = 'Prima di prenotare accetta il regolamento dell\'associazione: lo trovi nella prima pagina della tua area.';

    public function __construct(private CurrentMember $current, private Regulation $regulation) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (($this->regulation->pending($this->current->active())['blocks'] ?? false) === true) {
            throw ValidationException::withMessages(['ledger' => self::BLOCKED]);
        }

        return $next($request);
    }
}
