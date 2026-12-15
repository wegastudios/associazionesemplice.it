<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Payments;

use App\Modules\Core\Contracts\ApplicationPayments;

/**
 * La quota pagata online con la domanda di adesione (ApplicationPayments): il link firmato, che vale per 14 giorni, e il
 * passaggio dei pagamenti trattenuti alla decisione della segreteria (accolta: prima nota; respinta: da restituire).
 */
final readonly class ApplicationPaymentsService implements ApplicationPayments
{
    public function __construct(private OnlinePayments $payments) {}

    public function ready(): bool
    {
        return $this->payments->providers() !== [];
    }

    public function link(string $applicationId, string $slug): ?string
    {
        if (! $this->ready()) {
            return null;
        }
        $base = config('app.url');

        return rtrim(is_string($base) ? $base : '', '/').route('application.pay', ['slug' => $slug, 'token' => self::token($applicationId, time() + self::LINK_DAYS * 86400)], false);
    }

    public function paid(string $applicationId): ?array
    {
        return $this->payments->applicationPaid($applicationId);
    }

    public function accepted(string $applicationId, string $personId): ?string
    {
        return $this->payments->settleApplication($applicationId, $personId);
    }

    public function rejected(string $applicationId): int
    {
        return $this->payments->refundDueApplication($applicationId);
    }

    /** Il link: identificativo della domanda, scadenza e firma. Niente da conservare: la firma si riverifica. */
    public static function token(string $applicationId, int $expires): string
    {
        return $applicationId.'.'.$expires.'.'.self::signature($applicationId, $expires);
    }

    /** L'identificativo della domanda se il link è firmato bene e non è scaduto. */
    public static function verify(string $token): ?string
    {
        if (preg_match('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.(\d{10})\.([0-9a-f]{40})$/', $token, $m) !== 1) {
            return null;
        }
        if ((int) $m[2] < time() || ! hash_equals(self::signature($m[1], (int) $m[2]), $m[3])) {
            return null;
        }

        return $m[1];
    }

    private static function signature(string $applicationId, int $expires): string
    {
        $key = config('app.key');

        return substr(hash_hmac('sha256', 'apply-pay|'.$applicationId.'|'.$expires, is_string($key) ? $key : ''), 0, 40);
    }
}
