<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Payments;

/**
 * Klarna tramite Stripe: quando si può offrire (regole pure, senza rete). Dal KlarnaRules del plugin.
 * Klarna funziona solo in euro, per importi tra un minimo e un massimo, e vuole l'email di chi paga. I limiti sono
 * prudenti: l'ultima parola è di Klarna e di Stripe, che rifiutano comunque ciò che non accettano.
 */
final class KlarnaRules
{
    /** 35 €: prudente per Klarna via Stripe in Italia, così non si chiede a Stripe una sessione che rifiuterebbe. */
    public const MIN_CENTS = 3500;

    /** 10.000 €. */
    public const MAX_CENTS = 1000000;

    /** @return array{ok: bool, reason: string} ok = Klarna si può offrire per questo pagamento; reason = perché no (vuoto se sì) */
    public static function check(bool $enabled, int $amountCents, string $payerEmail, string $currency = 'EUR'): array
    {
        if (! $enabled) {
            return ['ok' => false, 'reason' => 'Klarna non è attivo.'];
        }
        if (strtoupper($currency) !== 'EUR') {
            return ['ok' => false, 'reason' => 'Klarna accetta solo pagamenti in euro.'];
        }
        if ($amountCents < self::MIN_CENTS || $amountCents > self::MAX_CENTS) {
            return ['ok' => false, 'reason' => 'Klarna accetta importi da '.self::euro(self::MIN_CENTS).' a '.self::euro(self::MAX_CENTS).'.'];
        }
        $email = trim($payerEmail);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'reason' => 'Klarna richiede l\'indirizzo email di chi paga.'];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Metodi di pagamento della Checkout Session di Stripe: con Klarna si elencano a mano (la carta resta sempre).
     *
     * @return list<string>
     */
    public static function paymentMethodTypes(bool $klarna): array
    {
        return $klarna ? ['card', 'klarna'] : ['card'];
    }

    /**
     * Una sessione Checkout completata ma non ancora pagata (Klarna e altri metodi differiti): si attende l'esito.
     *
     * @param  array<string, mixed>  $session  oggetto checkout.session di Stripe
     */
    public static function isDeferred(array $session): bool
    {
        return ($session['payment_status'] ?? '') === 'unpaid' && ($session['status'] ?? 'complete') === 'complete';
    }

    private static function euro(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }
}
